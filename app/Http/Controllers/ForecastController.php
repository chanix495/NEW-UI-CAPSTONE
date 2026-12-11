<?php

namespace App\Http\Controllers;

use App\Models\WeatherData;
use App\Services\MLService;
use App\Services\WeatherService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Serves the SARIMAX sales forecast and XGBoost spoilage predictions to the
 * Forecast and Spoilage pages, and lets owners/managers retrain on demand.
 */
class ForecastController extends Controller
{
    public function forecastPage()
    {
        return view('pages.forecast');
    }

    public function spoilagePage()
    {
        return view('pages.spoilage');
    }

    /**
     * Retrain and run the models (and refresh the OpenWeather forecast first).
     */
    public function run(Request $request, MLService $ml, WeatherService $weather): JsonResponse
    {
        $validated = $request->validate(['model' => 'required|in:sales,spoilage,all']);
        set_time_limit(600);

        $weatherError = null;
        try {
            $weather->syncForecast(); // OpenWeather if a key is set, otherwise Open-Meteo (no key)
            Cache::forget('weather.current');
        } catch (\Throwable $e) {
            $weatherError = $e->getMessage();
        }

        $results = [];
        foreach (['sales' => 'runSalesForecast', 'spoilage' => 'runSpoilagePrediction'] as $key => $method) {
            if ($validated['model'] === $key || $validated['model'] === 'all') {
                try {
                    $results[$key] = $ml->{$method}();
                } catch (\Throwable $e) {
                    $results[$key] = ['success' => false, 'message' => $e->getMessage()];
                }
            }
        }

        $success = collect($results)->every(fn ($r) => $r['success'] ?? false);

        return response()->json([
            'success' => $success,
            'message' => $success ? 'Models updated' : collect($results)->pluck('message')->filter()->implode(' | '),
            'weather_warning' => $weatherError,
            'results' => $results,
        ], $success ? 200 : 422);
    }

    /**
     * Data for the AI Sales Forecast page.
     */
    public function forecastData(): JsonResponse
    {
        $today = $this->today();
        $run = $this->latestRun('SARIMAX');

        $forecasts = DB::table('ai_forecasts as f')
            ->leftJoin('inventory_items as i', 'i.id', '=', 'f.inventory_item_id')
            ->where('f.forecast_date', '>=', $today->toDateString())
            ->orderBy('f.forecast_date')
            ->select('f.*', 'i.price_per_unit', 'i.stock_quantity', 'i.unit')
            ->get();

        if ($forecasts->isEmpty()) {
            return response()->json(['success' => true, 'has_forecast' => false, 'run' => $run, 'weather' => $this->weatherBlock($today)]);
        }

        // Compute row revenue consistently against current item prices so bounds always bracket the mean
        $forecasts = $forecasts->map(function ($r) {
            $price = $r->price_per_unit !== null ? (float) $r->price_per_unit : 0.0;
            $qty = (float) $r->predicted_sales_qty;
            $loQty = min($qty, max(0.0, (float) $r->lower_bound));
            $hiQty = max($qty, (float) $r->upper_bound);
            $rev = $price > 0 ? round($qty * $price, 2) : (float) $r->predicted_revenue;
            $revLo = $price > 0 ? min($rev, round($loQty * $price, 2)) : $rev;
            $revHi = $price > 0 ? max($rev, round($hiQty * $price, 2)) : $rev;

            $r->qty_norm = $qty;
            $r->qty_lo_norm = $loQty;
            $r->qty_hi_norm = $hiQty;
            $r->rev_norm = $rev;
            $r->rev_lo_norm = $revLo;
            $r->rev_hi_norm = $revHi;

            return $r;
        });

        // Daily totals with revenue and quantity confidence bands
        $daily = $forecasts->groupBy('forecast_date')->map(fn ($rows, $date) => [
            'date' => $date,
            'label' => Carbon::parse($date)->format('D M j'),
            'qty' => round($rows->sum('qty_norm'), 2),
            'qty_lower' => round($rows->sum('qty_lo_norm'), 2),
            'qty_upper' => round($rows->sum('qty_hi_norm'), 2),
            'revenue' => round($rows->sum('rev_norm'), 2),
            'revenue_lower' => round($rows->sum('rev_lo_norm'), 2),
            'revenue_upper' => round($rows->sum('rev_hi_norm'), 2),
            'temperature' => $this->floatOrNull($rows->first()->temperature),
            'humidity' => $this->floatOrNull($rows->first()->humidity),
            'rainfall' => $this->floatOrNull($rows->first()->rainfall),
        ])->values();

        $horizon = $daily->count();

        // Compare with the most recent recorded week: yesterday, or the last day sales were logged
        // (the vendor logbook ends 2024-12-31, so "the last 7 calendar days" would be empty).
        $refEnd = $this->lastSalesDay($today) ?? $today->copy()->subDay();
        $refDates = collect(range($horizon - 1, 0))->map(fn ($n) => $refEnd->copy()->subDays($n)->toDateString());
        $actuals = $this->dailySales($refEnd->copy()->subDays($horizon - 1), $refEnd);
        $lastPeriod = $refDates->map(fn ($d) => round($actuals['revenue'][$d] ?? 0, 2))->values();
        $lastPeriodQty = $refDates->map(fn ($d) => round($actuals['qty'][$d] ?? 0, 2))->values();
        $lastPeriodByFruit = collect($actuals['by_fruit'])->map(fn ($item) => [
            'revenue' => $refDates->map(fn ($d) => round($item['revenue'][$d] ?? 0, 2))->values(),
            'qty' => $refDates->map(fn ($d) => round($item['qty'][$d] ?? 0, 2))->values(),
        ])->all();
        $recentQty = $this->recentQtyByItem($refEnd->copy()->addDay(), 7);
        $seasonProfiles = $this->seasonalProfiles($today->month);

        $perFruitDaily = $forecasts->groupBy('fruit_name')->map(fn ($rows) => $rows->sortBy('forecast_date')->values()->map(fn ($r) => [
            'date' => $r->forecast_date,
            'label' => Carbon::parse($r->forecast_date)->format('D M j'),
            'qty' => round($r->qty_norm, 2),
            'qty_lower' => round($r->qty_lo_norm, 2),
            'qty_upper' => round($r->qty_hi_norm, 2),
            'revenue' => round($r->rev_norm, 2),
            'revenue_lower' => round($r->rev_lo_norm, 2),
            'revenue_upper' => round($r->rev_hi_norm, 2),
        ])->all())->all();

        $fruits = $forecasts->groupBy('fruit_name')->map(function ($rows, $name) use ($recentQty, $seasonProfiles) {
            $first = $rows->first();
            $current = round(($recentQty[$first->inventory_item_id] ?? 0) / 7, 2);
            $predicted = round($rows->avg('qty_norm'), 2);
            $total = round($rows->sum('qty_norm'), 2);
            $delta = round($predicted - $current, 2);
            $pct = $current > 0 ? $delta / $current * 100 : ($predicted > 0 ? 100 : 0);
            $season = $seasonProfiles[$first->inventory_item_id] ?? ['label' => 'In Season', 'tone' => 'blue', 'ratio' => null];

            return [
                'fruit' => $name,
                'unit' => $first->unit ?? 'kg',
                'current_per_day' => $current,
                'predicted_per_day' => $predicted,
                'predicted_total' => $total,
                'lower_total' => round($rows->sum('qty_lo_norm'), 2),
                'upper_total' => round($rows->sum('qty_hi_norm'), 2),
                'delta' => $delta,
                'trend' => $pct > 5 ? 'up' : ($pct < -5 ? 'down' : 'stable'),
                'season' => $season,
                'accuracy' => (float) $first->forecast_accuracy,
                'model' => $first->model,
                'stock' => (float) $first->stock_quantity,
                'recommendation' => $this->stockRecommendation($total, (float) $first->stock_quantity, $pct, $first->unit ?? 'kg', $season['label']),
            ];
        })->sortByDesc('predicted_total')->values();

        $predictedRevenue = $daily->sum('revenue');
        $lastRevenue = $lastPeriod->sum();
        $change = $lastRevenue > 0 ? ($predictedRevenue - $lastRevenue) / $lastRevenue * 100 : null;

        // Weather is shown next to the forecast (not a model input); attach each day's outlook
        $weather = $this->weatherBlock($today);
        $weatherByDate = collect($weather['forecast'])->keyBy('date');
        $daily = $daily->map(fn ($d) => array_merge($d, [
            'temperature' => $weatherByDate[$d['date']]['temperature'] ?? $d['temperature'],
            'temp_max' => $weatherByDate[$d['date']]['temp_max'] ?? null,
            'humidity' => $weatherByDate[$d['date']]['humidity'] ?? $d['humidity'],
            'rainfall' => $weatherByDate[$d['date']]['rainfall'] ?? $d['rainfall'],
            'condition' => $weatherByDate[$d['date']]['condition'] ?? null,
        ]))->values();

        return response()->json([
            'success' => true,
            'has_forecast' => true,
            'run' => $run,
            'summary' => [
                'horizon' => $horizon,
                'predicted_qty' => round($daily->sum('qty'), 2),
                'predicted_revenue' => round($predictedRevenue, 2),
                'revenue_change_pct' => $change === null ? null : round($change, 1),
                'demand_level' => $change === null ? 'New' : ($change > 10 ? 'High' : ($change < -10 ? 'Low' : 'Normal')),
                'accuracy' => $run['metrics']['overall_accuracy'] ?? null,
                'generated_at' => Carbon::parse($forecasts->max('created_at'))->toIso8601String(),
            ],
            'daily' => $daily,
            'last_period' => $lastPeriod,
            'last_period_qty' => $lastPeriodQty,
            'last_period_by_fruit' => $lastPeriodByFruit,
            'per_fruit_daily' => $perFruitDaily,
            'reference_end' => $refEnd->toDateString(),
            'fruits' => $fruits,
            'weather' => $weather,
            'insights' => $this->insights($daily, $fruits, $today, $refEnd),
        ]);
    }

    /**
     * Plain-language insights from the sales forecast read together with the weather outlook.
     * Weather is not a model input, so weather insights are advisories (handling, display,
     * restocking), not changes to the predicted numbers.
     *
     * @return array<int, array{type: string, tone: string, title: string, text: string}>
     */
    private function insights($daily, $fruits, Carbon $today, Carbon $refEnd): array
    {
        $out = [];
        $add = function (string $type, string $tone, string $title, string $text) use (&$out) {
            $out[] = compact('type', 'tone', 'title', 'text');
        };
        $dayName = fn ($d) => Carbon::parse($d['date'])->format('l, M j');
        $kg = fn ($v) => number_format((float) $v, 0) . ' kg';
        $peso = fn ($v) => '₱' . number_format((float) $v, 0);

        // 1. Busiest / slowest day of the forecast and its weather
        $peak = $daily->sortByDesc('revenue')->first();
        $low = $daily->sortBy('revenue')->first();
        if ($peak) {
            $w = $peak['temperature'] !== null
                ? sprintf(' Weather: %s, about %d°C%s.', strtolower($peak['condition'] ?? 'mixed'), round($peak['temperature']),
                    ($peak['rainfall'] ?? 0) >= 1 ? sprintf(', %.1f mm rain', $peak['rainfall']) : '')
                : '';
            $add('sales', 'violet', 'Busiest day: ' . $dayName($peak),
                "Expected {$peso($peak['revenue'])} ({$kg($peak['qty'])}). Have full stock on display that morning.{$w}");
        }
        if ($low && $peak && $low['date'] !== $peak['date']) {
            $add('sales', 'gray', 'Slowest day: ' . $dayName($low),
                "Expected {$peso($low['revenue'])}. A good day for a smaller delivery or to clear older batches.");
        }

        // 2. Rain: may reduce walk-in buyers at an open stall
        $rainy = $daily->filter(fn ($d) => ($d['rainfall'] ?? 0) >= 5);
        if ($rainy->isNotEmpty()) {
            $names = $rainy->map(fn ($d) => Carbon::parse($d['date'])->format('D') . sprintf(' (%.0f mm)', $d['rainfall']))->implode(', ');
            $rainRevenue = $rainy->sum('revenue');
            $add('weather', 'blue', 'Rain expected: ' . $names,
                "The forecast expects {$peso($rainRevenue)} on these days based on past sales patterns. Heavy rain can keep buyers away, so order fast-spoiling fruit (papaya, rambutan, lanzones) conservatively and keep stock covered and dry.");
        }

        // 3. Heat: faster ripening and spoilage
        $hot = $daily->filter(fn ($d) => ($d['temp_max'] ?? $d['temperature'] ?? 0) >= 32);
        if ($hot->isNotEmpty()) {
            $names = $hot->map(fn ($d) => Carbon::parse($d['date'])->format('D'))->implode(', ');
            $add('weather', 'red', 'Hot days ahead: ' . $names,
                'High temperatures speed up ripening. Sell older batches first (FIFO), keep fruit in the shade, and avoid over-ordering soft fruit like mango and papaya for these days.');
        }

        // 4. Humidity: mould risk for thin-skinned fruit
        $humid = $daily->filter(fn ($d) => ($d['humidity'] ?? 0) >= 85);
        if ($humid->count() >= 2) {
            $add('weather', 'amber', 'Very humid week (' . $humid->count() . ' days ≥ 85% RH)',
                'Humidity encourages mould on rambutan, lanzones and mangosteen. Check these batches daily and keep air flowing around the crates.');
        }

        // 5. Pleasant weather on a high-demand day
        $good = $daily->filter(fn ($d) => $d['temperature'] !== null && ($d['rainfall'] ?? 0) < 1 && ($d['temp_max'] ?? $d['temperature']) < 32)
            ->sortByDesc('revenue')->first();
        if ($good && (!$peak || $good['date'] !== $peak['date'] || $rainy->isEmpty())) {
            $add('weather', 'green', 'Best selling conditions: ' . $dayName($good),
                "Dry and comfortable weather on a day with {$peso($good['revenue'])} expected. A good day for promos or a bigger display.");
        }

        // 6. Top fruits and restock needs
        $top = collect($fruits)->take(3)->pluck('fruit')->implode(', ');
        if ($top) {
            $add('sales', 'violet', 'Top demand this week', "{$top} lead the forecast. Prioritise these in the next order.");
        }
        $short = collect($fruits)->filter(fn ($f) => $f['stock'] < $f['predicted_total']);
        if ($short->isNotEmpty()) {
            $list = $short->take(4)->map(fn ($f) => $f['fruit'] . ' (' . number_format($f['predicted_total'] - $f['stock'], 0) . ' ' . $f['unit'] . ')')->implode(', ');
            $add('stock', 'amber', $short->count() . ' fruit(s) below forecast demand', "Restock to cover the next {$daily->count()} days: {$list}" . ($short->count() > 4 ? ', …' : '') . '.');
        }

        // 7. Weekend vs weekday pattern learned from the sales history
        $weekend = $daily->filter(fn ($d) => Carbon::parse($d['date'])->isWeekend());
        $weekday = $daily->reject(fn ($d) => Carbon::parse($d['date'])->isWeekend());
        if ($weekend->isNotEmpty() && $weekday->isNotEmpty() && $weekday->avg('revenue') > 0) {
            $diff = ($weekend->avg('revenue') - $weekday->avg('revenue')) / $weekday->avg('revenue') * 100;
            if (abs($diff) >= 3) {
                $add('sales', 'violet', sprintf('Weekends %s%.0f%% vs weekdays', $diff > 0 ? '+' : '', $diff),
                    $diff > 0 ? 'Your sales history shows busier weekends. Schedule deliveries for Friday/Saturday morning.'
                              : 'Your sales history shows quieter weekends. Keep weekend orders smaller.');
            }
        }

        // 8. Philippine seasonal harvest context for the forecast month
        $monthName = $today->format('F');
        $peakFruits = collect($fruits)->filter(fn ($f) => ($f['season']['label'] ?? '') === 'Peak Season')->pluck('fruit');
        $offFruits = collect($fruits)->filter(fn ($f) => ($f['season']['label'] ?? '') === 'Off-Season')->pluck('fruit');
        if ($peakFruits->isNotEmpty() || $offFruits->isNotEmpty()) {
            $parts = [];
            if ($peakFruits->isNotEmpty()) {
                $parts[] = 'Peak season in ' . $monthName . ': ' . $peakFruits->take(4)->implode(', ') . ' — expect stronger supply and buyer demand.';
            }
            if ($offFruits->isNotEmpty()) {
                $parts[] = 'Off-season / leaner volume: ' . $offFruits->take(4)->implode(', ') . ' — order cautiously based on supplier availability.';
            }
            $add('sales', 'green', $monthName . ' tropical harvest cycle', implode(' ', $parts));
        }

        // 9. Data freshness
        $gap = $refEnd->diffInDays($today->copy()->subDay());
        if ($gap >= 7) {
            $add('data', 'gray', 'Forecast is based on the sales logbook',
                "The last recorded sale is {$refEnd->format('M j, Y')}. Predictions follow your weekly and long-term patterns; log new sales in the POS so the forecast tracks current demand.");
        }

        return $out;
    }

    /** Last local date with a completed sale on or before yesterday. */
    private function lastSalesDay(Carbon $today): ?Carbon
    {
        $max = DB::table('sales_transactions')->where('type', 'sale')->where('status', 'completed')
            ->where('created_at', '<', $today->copy()->setTimezone(config('app.timezone')))
            ->max('created_at');

        return $max ? Carbon::parse($max, config('app.timezone'))->setTimezone(config('services.openweather.timezone'))->startOfDay() : null;
    }

    /**
     * Data for the Spoilage Prediction page.
     */
    public function spoilageData(): JsonResponse
    {
        $run = $this->latestRun('XGBoost');
        $date = DB::table('spoilage_predictions')->max('prediction_date');

        if (!$date) {
            return response()->json(['success' => true, 'has_predictions' => false, 'run' => $run, 'weather' => $this->weatherBlock($this->today())]);
        }

        $rows = DB::table('spoilage_predictions as p')
            ->join('inventory_batches as b', 'b.id', '=', 'p.inventory_batch_id')
            ->join('inventory_items as i', 'i.id', '=', 'p.inventory_item_id')
            ->where('p.prediction_date', $date)
            ->where('b.status', 'available')
            ->where('b.quantity', '>', 0)
            ->select('p.*', 'b.batch_code', 'b.quantity', 'b.expiry_date', 'b.received_date', 'i.name as fruit', 'i.unit', 'i.price_per_unit')
            ->orderBy('p.horizon_day')
            ->get();

        $current = $rows->where('horizon_day', 0)->sortByDesc('risk_score')->values()->map(fn ($r) => [
            'batch_id' => $r->inventory_batch_id,
            'fruit' => $r->fruit,
            'batch_code' => $r->batch_code,
            'quantity' => (float) $r->quantity,
            'unit' => $r->unit,
            'value_at_risk' => round($r->quantity * $r->price_per_unit * $r->risk_score / 100, 2),
            'expiry_date' => $r->expiry_date,
            'stock_age_days' => (float) $r->stock_age_days,
            'turnover_rate' => (float) $r->turnover_rate,
            'sales_trend' => (float) $r->sales_trend,
            'temperature' => $this->floatOrNull($r->temperature),
            'humidity' => $this->floatOrNull($r->humidity),
            'rainfall' => $this->floatOrNull($r->rainfall),
            'risk_score' => (float) $r->risk_score,
            'risk_level' => $r->risk_level,
            'recommendation' => $r->recommendation,
        ]);

        $levels = ['Critical', 'High Risk', 'Moderate', 'Low Risk', 'Fresh'];
        $counts = collect($levels)->mapWithKeys(fn ($l) => [$l => $current->where('risk_level', $l)->count()]);

        // 7-day projection for the riskiest batches
        $timeline = $current->take(5)->map(fn ($b) => [
            'label' => "{$b['fruit']} {$b['batch_code']}",
            'data' => $rows->where('inventory_batch_id', $b['batch_id'])->sortBy('horizon_day')->pluck('risk_score')->map(fn ($v) => (float) $v)->values(),
        ])->values();

        return response()->json([
            'success' => true,
            'has_predictions' => true,
            'run' => $run,
            'prediction_date' => $date,
            'summary' => [
                'counts' => $counts,
                'avg_risk' => round($current->avg('risk_score') ?? 0, 1),
                'value_at_risk' => round($current->sum('value_at_risk'), 2),
                'batches' => $current->count(),
            ],
            'batches' => $current,
            'timeline' => $timeline,
            'horizon_labels' => $rows->pluck('horizon_day')->unique()->sort()->values()
                ->map(fn ($h) => $h === 0 ? 'Today' : Carbon::parse($date)->addDays($h)->format('D M j')),
            'weather' => $this->weatherBlock($this->today()),
        ]);
    }

    public function weather(): JsonResponse
    {
        return response()->json(['success' => true] + $this->weatherBlock($this->today()));
    }

    private function weatherBlock(Carbon $today): array
    {
        $current = null;
        $error = null;
        $forecastError = null;
        $service = app(WeatherService::class);

        if ($service->isConfigured() || config('services.openweather.history_fallback') === 'open-meteo') {
            try {
                Cache::remember('weather.forecast.sync', now()->addHours(3), fn () => $service->syncForecast());
            } catch (\Throwable $e) {
                $forecastError = $e->getMessage();
            }

            try {
                $current = Cache::remember('weather.current', now()->addMinutes(5), fn () => $service->current());
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        } else {
            $error = 'OPENWEATHER_API_KEY is not set';
            $forecastError = $error;
        }

        // Keep the 7-day outlook fresh even if nobody pressed Refresh today
        if (!WeatherData::where('date', $today->toDateString())->exists()) {
            try {
                Cache::remember('weather.synced.' . $today->toDateString(), now()->addHours(3), fn () => $service->syncForecast());
            } catch (\Throwable $e) {
                $error = $error ?? $e->getMessage();
            }
        }

        $weatherDays = WeatherData::where('date', '>=', $today->toDateString())->orderBy('date')->limit(7)->get();
        $latestForecast = $weatherDays->where('is_forecast', true)->sortByDesc('updated_at')->first();
        $forecastUpdatedAt = $latestForecast?->updated_at?->toIso8601String();
        $forecastSource = $latestForecast?->source;
        $forecastStale = !$latestForecast || $latestForecast->updated_at->lt(now()->subHours(6));

        $days = $weatherDays
            ->map(fn ($w) => [
                'date' => $w->date->toDateString(),
                'label' => $w->date->format('D'),
                'temperature' => $this->floatOrNull($w->temperature),
                'temp_min' => $this->floatOrNull($w->temp_min),
                'temp_max' => $this->floatOrNull($w->temp_max),
                'humidity' => $this->floatOrNull($w->humidity),
                'rainfall' => $this->floatOrNull($w->rainfall),
                'condition' => $w->condition,
            ]);

        return [
            'current' => $current,
            'forecast' => $days,
            'error' => $error,
            'forecast_error' => $forecastError,
            'city' => config('services.openweather.city'),
            'forecast_source' => $forecastSource,
            'forecast_updated_at' => $forecastUpdatedAt,
            'forecast_stale' => $forecastStale,
        ];
    }

    private function latestRun(string $model): ?array
    {
        $run = DB::table('ml_model_runs')->where('model', $model)->latest('id')->first();
        if (!$run) {
            return null;
        }

        return [
            'status' => $run->status,
            'message' => $run->message,
            'training_rows' => $run->training_rows,
            'metrics' => json_decode($run->metrics ?? 'null', true),
            'trained_at' => Carbon::parse($run->created_at)->toIso8601String(),
        ];
    }

    /** Actual daily sales (local dates) between two dates inclusive, overall and per fruit. */
    private function dailySales(Carbon $from, Carbon $to): array
    {
        $offset = Carbon::now(config('services.openweather.timezone'))->format('P');
        $appOffset = Carbon::now(config('app.timezone'))->format('P');

        $rows = DB::table('sales_transactions as st')
            ->join('sales_items as si', 'si.sale_transaction_id', '=', 'st.id')
            ->join('inventory_items as ii', 'ii.id', '=', 'si.inventory_item_id')
            ->where('st.type', 'sale')->where('st.status', 'completed')->where('si.quantity', '>', 0)
            ->whereRaw('DATE(CONVERT_TZ(st.created_at, ?, ?)) BETWEEN ? AND ?', [$appOffset, $offset, $from->toDateString(), $to->toDateString()])
            ->selectRaw('DATE(CONVERT_TZ(st.created_at, ?, ?)) as d, ii.name as fruit, SUM(si.total_amount) as revenue, SUM(si.quantity) as qty', [$appOffset, $offset])
            ->groupBy('d', 'ii.name')
            ->get();

        $revenue = [];
        $qty = [];
        $byFruit = [];
        foreach ($rows as $row) {
            $d = (string) $row->d;
            $f = (string) $row->fruit;
            $rVal = (float) $row->revenue;
            $qVal = (float) $row->qty;
            $revenue[$d] = ($revenue[$d] ?? 0.0) + $rVal;
            $qty[$d] = ($qty[$d] ?? 0.0) + $qVal;
            $byFruit[$f]['revenue'][$d] = ($byFruit[$f]['revenue'][$d] ?? 0.0) + $rVal;
            $byFruit[$f]['qty'][$d] = ($byFruit[$f]['qty'][$d] ?? 0.0) + $qVal;
        }

        return ['revenue' => $revenue, 'qty' => $qty, 'by_fruit' => $byFruit];
    }

    /** Classify each fruit's seasonal demand in `$targetMonth` (1..12) from historical sales. */
    private function seasonalProfiles(int $targetMonth): array
    {
        $offset = Carbon::now(config('services.openweather.timezone'))->format('P');
        $appOffset = Carbon::now(config('app.timezone'))->format('P');

        $dailyRows = DB::table('sales_items as si')
            ->join('sales_transactions as st', 'st.id', '=', 'si.sale_transaction_id')
            ->where('st.type', 'sale')->where('st.status', 'completed')->where('si.quantity', '>', 0)
            ->selectRaw('si.inventory_item_id, DATE(CONVERT_TZ(st.created_at, ?, ?)) as d, SUM(si.quantity) as qty', [$appOffset, $offset])
            ->groupBy('si.inventory_item_id', 'd')
            ->get();

        $demoRows = DB::table('forecast_training_samples')
            ->selectRaw('inventory_item_id, sale_date as d, SUM(quantity) as qty')
            ->groupBy('inventory_item_id', 'd')
            ->get();

        $byItemMonth = [];
        foreach ($dailyRows->concat($demoRows) as $row) {
            $month = (int) substr((string) $row->d, 5, 2);
            if ($month < 1 || $month > 12) {
                continue;
            }
            $id = (int) $row->inventory_item_id;
            $byItemMonth[$id][$month][] = (float) $row->qty;
        }

        $profiles = [];
        foreach ($byItemMonth as $id => $months) {
            if (count($months) < 3 || !isset($months[$targetMonth])) {
                $profiles[$id] = ['label' => 'Year-Round / New', 'tone' => 'gray', 'ratio' => null];
                continue;
            }
            $monthAvgs = array_map(fn ($vals) => array_sum($vals) / count($vals), $months);
            $overallAvg = array_sum($monthAvgs) / count($monthAvgs);
            if ($overallAvg <= 0) {
                $profiles[$id] = ['label' => 'Year-Round / New', 'tone' => 'gray', 'ratio' => null];
                continue;
            }
            $ratio = $monthAvgs[$targetMonth] / $overallAvg;
            if ($ratio >= 1.25) {
                $profiles[$id] = ['label' => 'Peak Season', 'tone' => 'green', 'ratio' => round($ratio, 2)];
            } elseif ($ratio <= 0.75) {
                $profiles[$id] = ['label' => 'Off-Season', 'tone' => 'amber', 'ratio' => round($ratio, 2)];
            } else {
                $profiles[$id] = ['label' => 'In Season', 'tone' => 'blue', 'ratio' => round($ratio, 2)];
            }
        }

        return $profiles;
    }

    private function recentQtyByItem(Carbon $today, int $days): array
    {
        $since = $today->copy()->subDays($days)->setTimezone(config('app.timezone'));
        $until = $today->copy()->setTimezone(config('app.timezone'));

        return DB::table('sales_transactions as st')
            ->join('sales_items as si', 'si.sale_transaction_id', '=', 'st.id')
            ->where('st.type', 'sale')->where('st.status', 'completed')->where('si.quantity', '>', 0)
            ->whereBetween('st.created_at', [$since, $until])
            ->groupBy('si.inventory_item_id')
            ->selectRaw('si.inventory_item_id, SUM(si.quantity) as qty')
            ->pluck('qty', 'inventory_item_id')
            ->map(fn ($v) => (float) $v)
            ->all();
    }

    private function stockRecommendation(float $demand, float $stock, float $changePct, string $unit, string $seasonLabel = 'In Season'): array
    {
        if ($seasonLabel === 'Off-Season' && $stock <= 0 && $demand < 5) {
            return ['text' => 'Off-season: order only if supplied', 'tone' => 'gray'];
        }
        if ($stock < $demand) {
            $short = ceil($demand - $stock);
            return ['text' => "Restock {$short} {$unit} to cover demand", 'tone' => $stock < $demand / 2 ? 'red' : 'amber'];
        }
        if ($changePct < -10) {
            return ['text' => 'Demand falling: reduce next order', 'tone' => 'amber'];
        }
        if ($stock > $demand * 1.5 && $demand > 0) {
            return ['text' => 'Overstocked: consider a promo', 'tone' => 'amber'];
        }
        return ['text' => $changePct > 10 ? 'Demand rising: stock is sufficient' : 'Maintain current stock', 'tone' => 'green'];
    }

    private function floatOrNull($value): ?float
    {
        return $value === null ? null : (float) $value;
    }

    private function today(): Carbon
    {
        return Carbon::now(config('services.openweather.timezone'))->startOfDay();
    }
}
