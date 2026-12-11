<x-app-layout>
<x-slot name="title">AI Sales Forecast — FreshTrack</x-slot>

<div x-data="forecastPage()" x-init="load()">

{{-- Header --}}
<div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-7 fade-up">
    <div class="flex items-center gap-4">
        <div class="w-12 h-12 bg-gray-100 border border-gray-200 rounded-2xl flex items-center justify-center">
            <svg class="w-6 h-6 text-gray-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
        </div>
        <div>
            <h1 class="text-[26px] font-black text-gray-900">AI Sales Forecast</h1>
            <p class="text-[13.5px] text-gray-500 mt-0.5">
                SARIMA demand model on your sales history · weather shown for insights
                <template x-if="run"><span> · Trained <span x-text="fmtDate(run.trained_at)"></span></span></template>
                <template x-if="summary.accuracy != null"><span> · <span x-text="summary.accuracy.toFixed(1)"></span>% accuracy</span></template>
            </p>
        </div>
    </div>
    <div class="flex items-center gap-3">
        <span class="flex items-center gap-2 badge badge-violet px-3.5 py-2 text-[12px]">
            <span class="w-2 h-2 rounded-full" :class="hasForecast ? 'bg-violet-500 pulse-dot' : 'bg-gray-400'"></span>
            <span x-text="hasForecast ? 'SARIMAX Active' : 'Not trained yet'"></span>
        </span>
        <button class="btn btn-outline btn-md text-[13px]" @click="retrain()" :disabled="running">
            <svg class="w-4 h-4" :class="running && 'animate-spin'" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            <span x-text="running ? 'Training model…' : 'Refresh Forecast'"></span>
        </button>
    </div>
</div>

{{-- Status messages --}}
<template x-if="message">
    <div class="card p-4 mb-5 border-l-4" :class="messageOk ? 'border-violet-400' : 'border-red-400'">
        <p class="text-[13px] font-semibold" :class="messageOk ? 'text-gray-700' : 'text-red-600'" x-text="message"></p>
    </div>
</template>
<template x-if="weather.error">
    <div class="card p-4 mb-5 border-l-4 border-amber-400">
        <p class="text-[12.5px] text-gray-600"><span class="font-semibold text-amber-600">Weather:</span> <span x-text="weather.error"></span>. The forecast still works; weather insights may be missing.</p>
    </div>
</template>

<template x-if="loading">
    <div class="card p-10 text-center text-gray-400 text-[13px]">Loading forecast…</div>
</template>

<template x-if="!loading && !hasForecast">
    <div class="card p-10 text-center">
        <p class="font-bold text-gray-900 text-[15px]">No forecast yet</p>
        <p class="text-[13px] text-gray-500 mt-1">Click <b>Refresh Forecast</b> to train the model on your sales history.</p>
        <p class="text-[12px] text-red-500 mt-2" x-show="run && run.message" x-text="run && run.message"></p>
    </div>
</template>

<div x-show="!loading && hasForecast" x-cloak>

{{-- Summary Cards --}}
<div class="grid grid-cols-2 md:grid-cols-4 gap-4 mb-7 fade-up delay-1">
    <div class="card shimmer card-lift p-5">
        <div class="icon-ring mb-3"><svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg></div>
        <p class="text-[24px] font-black text-gray-900" x-text="num(summary.predicted_qty) + ' kg'"></p>
        <p class="text-[12.5px] font-semibold text-gray-600">Predicted Demand</p>
        <p class="text-[11.5px] text-gray-400 mt-0.5" x-text="'Next ' + summary.horizon + ' days, all fruits'"></p>
    </div>
    <div class="card shimmer card-lift p-5">
        <div class="icon-ring mb-3"><svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>
        <p class="text-[24px] font-black text-gray-900" x-text="peso(summary.predicted_revenue)"></p>
        <p class="text-[12.5px] font-semibold text-gray-600">Expected Revenue</p>
        <p class="text-[11.5px] mt-0.5" :class="(summary.revenue_change_pct ?? 0) >= 0 ? 'text-green-600' : 'text-red-500'"
           x-text="summary.revenue_change_pct == null ? 'No prior period' : (summary.revenue_change_pct >= 0 ? '+' : '') + summary.revenue_change_pct + '% vs last ' + summary.horizon + ' days'"></p>
    </div>
    <div class="card shimmer card-lift p-5">
        <div class="icon-ring mb-3"><svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M16 8v8m-4-5v5m-4-2v2m-2 4h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg></div>
        <p class="text-[24px] font-black text-gray-900" x-text="summary.demand_level + (summary.demand_level === 'High' ? ' ↑' : summary.demand_level === 'Low' ? ' ↓' : '')"></p>
        <p class="text-[12.5px] font-semibold text-gray-600">Demand Level</p>
        <p class="text-[11.5px] text-gray-400 mt-0.5">Compared with recent sales</p>
    </div>
    <div class="card shimmer card-lift p-5">
        <div class="icon-ring mb-3"><svg fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg></div>
        <p class="text-[24px] font-black text-gray-900" x-text="summary.accuracy != null ? summary.accuracy.toFixed(1) + '%' : '—'"></p>
        <p class="text-[12.5px] font-semibold text-gray-600">Forecast Accuracy</p>
        <p class="text-[11.5px] text-gray-400 mt-0.5">How well recent sales were predicted</p>
    </div>
</div>

{{-- Sales forecast + weather, side by side --}}
<div class="grid grid-cols-1 lg:grid-cols-3 gap-5 mb-6 fade-up delay-2">
    <div class="card p-6 lg:col-span-2">
        <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
            <div>
                <div class="flex items-center gap-2">
                    <h3 class="font-bold text-gray-900 text-[15px]">Sales Forecast</h3>
                    <span class="badge badge-violet text-[11px]">SARIMAX</span>
                </div>
                <p class="text-[12px] text-gray-400 mt-0.5">
                    <span x-text="selectedFruit === 'all' ? 'All fruits' : selectedFruit"></span> ·
                    <span x-text="chartMetric === 'revenue' ? 'Predicted daily revenue' : 'Predicted daily demand (kg)'"></span>
                    vs. last recorded <span x-text="daily.length"></span> days<template x-if="referenceEnd"><span> (to <span x-text="fmtDay(referenceEnd)"></span>)</span></template>
                </p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <select x-model="selectedFruit" @change="drawLineChart()"
                        class="text-[12px] font-semibold text-gray-700 bg-gray-50 border border-gray-200 rounded-lg px-2.5 py-1.5 focus:outline-none focus:ring-2 focus:ring-violet-200">
                    <option value="all">All Fruits</option>
                    <template x-for="f in fruits" :key="f.fruit">
                        <option :value="f.fruit" x-text="f.fruit"></option>
                    </template>
                </select>
                <div class="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5 text-[11.5px] font-semibold">
                    <button type="button" @click="chartMetric = 'revenue'; drawLineChart()"
                            :class="chartMetric === 'revenue' ? 'bg-white text-violet-700 shadow-xs' : 'text-gray-500 hover:text-gray-700'"
                            class="px-2.5 py-1 rounded-md transition">₱ Revenue</button>
                    <button type="button" @click="chartMetric = 'qty'; drawLineChart()"
                            :class="chartMetric === 'qty' ? 'bg-white text-violet-700 shadow-xs' : 'text-gray-500 hover:text-gray-700'"
                            class="px-2.5 py-1 rounded-md transition">kg Volume</button>
                </div>
                <button type="button" @click="showBand = !showBand; drawLineChart()"
                        :class="showBand ? 'bg-violet-50 text-violet-700 border-violet-200' : 'bg-gray-50 text-gray-500 border-gray-200'"
                        class="text-[11.5px] font-semibold border rounded-lg px-2.5 py-1.5 transition">
                    95% Band
                </button>
            </div>
        </div>
        <div class="relative h-[280px]">
            <canvas id="forecastLineChart"></canvas>
        </div>
    </div>

    <div class="card p-6">
        <div class="flex items-start justify-between mb-4">
            <div>
                <h3 class="font-bold text-gray-900 text-[15px]">Weather · <span x-text="weather.city"></span></h3>
                <p class="text-[12px] text-gray-400 mt-0.5">7-day outlook, used for the insights below</p>
            </div>
            <template x-if="weather.current">
                <div class="text-right">
                    <p class="text-[20px] font-black text-gray-900"><span x-text="weatherIcon(weather.current.condition)"></span> <span x-text="weather.current.temperature"></span>°C</p>
                    <p class="text-[11px] text-gray-500 capitalize" x-text="(weather.current.description || '') + ' · ' + weather.current.humidity + '% RH'"></p>
                </div>
            </template>
        </div>
        <div class="space-y-1.5">
            <template x-for="d in daily" :key="d.date">
                <div class="flex items-center gap-3 bg-gray-50 border border-gray-100 rounded-xl px-3 py-2">
                    <span class="w-10 text-[12px] font-bold text-gray-600" x-text="d.label.split(' ')[0]"></span>
                    <span class="text-[17px] w-6 text-center" x-text="weatherIcon(d.condition)"></span>
                    <span class="w-12 text-[13px] font-black text-gray-900" x-text="d.temperature != null ? Math.round(d.temperature) + '°' : '—'"></span>
                    <span class="w-14 text-[11px] text-blue-600 font-semibold" x-text="d.rainfall != null ? d.rainfall.toFixed(1) + ' mm' : '—'"></span>
                    <span class="w-12 text-[11px] text-gray-500" x-text="d.humidity != null ? Math.round(d.humidity) + '%' : ''"></span>
                    <span class="ml-auto text-[12px] font-bold text-violet-700" x-text="peso(d.revenue)" title="Forecast revenue"></span>
                </div>
            </template>
        </div>
        <p class="text-[10.5px] text-gray-400 mt-3">Right column: forecast revenue for that day.</p>
    </div>
</div>

{{-- Insights --}}
<div class="card p-6 mb-6 fade-up delay-3" x-show="insights.length">
    <div class="flex items-center justify-between mb-4">
        <div>
            <h3 class="font-bold text-gray-900 text-[15px]">Insights</h3>
            <p class="text-[12px] text-gray-400 mt-0.5">The sales forecast read together with the weather outlook</p>
        </div>
        <span class="badge badge-green text-[11px]" x-text="insights.length + ' insights'"></span>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
        <template x-for="(ins, i) in insights" :key="i">
            <div class="rounded-xl border p-4" :class="insightClass(ins.tone)">
                <div class="flex items-center gap-2 mb-1.5">
                    <span class="text-[15px]" x-text="insightIcon(ins.type)"></span>
                    <span class="text-[10.5px] uppercase tracking-wide font-bold opacity-70" x-text="ins.type"></span>
                </div>
                <p class="font-bold text-gray-900 text-[13.5px]" x-text="ins.title"></p>
                <p class="text-[12.5px] text-gray-600 mt-1 leading-relaxed" x-text="ins.text"></p>
            </div>
        </template>
    </div>
</div>

<div class="card p-6 mb-7 fade-up delay-3">
    <div class="flex items-center justify-between mb-5">
        <div><h3 class="font-bold text-gray-900 text-[15px]">Fruit-by-Fruit Demand Forecast</h3><p class="text-[12px] text-gray-400 mt-0.5">Average kg/day: last 7 days vs predicted</p></div>
        <span class="badge badge-green text-[11px]">Grouped Bar</span>
    </div>
    <canvas id="forecastBarChart" height="90"></canvas>
</div>

{{-- Forecast Table --}}
<div class="card overflow-hidden mb-7 fade-up delay-4">
    <div class="px-6 py-4 border-b border-gray-100 flex items-center justify-between">
        <div><h3 class="font-bold text-gray-900 text-[15px]">Detailed Forecast by Fruit</h3><p class="text-[12px] text-gray-400 mt-0.5">SARIMAX predictions compared against current stock</p></div>
    </div>
    <div class="overflow-x-auto">
        <table class="tbl w-full">
            <thead><tr>
                <th class="text-left">Fruit</th><th class="text-left">Season</th><th class="text-left">Current/Day</th><th class="text-left">Predicted/Day</th><th class="text-left">Δ Change</th><th class="text-left">Trend</th><th class="text-left">7-Day Demand (95% CI)</th><th class="text-left">Stock</th><th class="text-left">Accuracy</th><th class="text-left">Recommendation</th>
            </tr></thead>
            <tbody>
            <template x-for="f in fruits" :key="f.fruit">
                <tr>
                    <td><div class="flex items-center gap-2"><div class="w-8 h-8 bg-gradient-to-br from-green-400 to-teal-500 rounded-xl flex items-center justify-center"><svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg></div><span class="font-semibold text-gray-800 text-[13.5px]" x-text="f.fruit"></span></div></td>
                    <td><span class="badge text-[11px]" :class="{'badge-green': f.season?.tone==='green', 'badge-amber': f.season?.tone==='amber', 'badge-violet': f.season?.tone==='blue', 'bg-gray-100 text-gray-600': !f.season || f.season.tone==='gray'}" x-text="f.season?.label || 'In Season'"></span></td>
                    <td class="text-gray-500 text-[13px]" x-text="f.current_per_day + ' ' + f.unit"></td>
                    <td class="font-bold text-gray-900" x-text="f.predicted_per_day + ' ' + f.unit"></td>
                    <td><span class="font-bold" :class="f.delta >= 0 ? 'text-green-600' : 'text-red-500'" x-text="(f.delta >= 0 ? '+' : '') + f.delta + ' ' + f.unit"></span></td>
                    <td><span class="font-semibold text-[13px]" :class="{'text-green-600': f.trend==='up', 'text-red-500': f.trend==='down', 'text-blue-600': f.trend==='stable'}"
                              x-text="{up:'↑ Rising', down:'↓ Declining', stable:'→ Stable'}[f.trend]"></span></td>
                    <td class="text-[12.5px] text-gray-600"><b class="text-gray-900" x-text="f.predicted_total"></b> <span x-text="'(' + f.lower_total + '–' + f.upper_total + ')'"></span></td>
                    <td class="text-[13px]" :class="f.stock < f.predicted_total ? 'text-red-600 font-semibold' : 'text-gray-600'" x-text="f.stock + ' ' + f.unit"></td>
                    <td>
                        <template x-if="f.model === 'SARIMAX'">
                            <div class="flex items-center gap-2">
                                <div class="progress-bar w-16"><div class="progress-fill bg-violet-600" :style="'width:' + f.accuracy + '%'"></div></div>
                                <span class="text-[12px] font-bold text-gray-700" x-text="Math.round(f.accuracy) + '%'"></span>
                            </div>
                        </template>
                        <template x-if="f.model !== 'SARIMAX'"><span class="text-[11.5px] text-gray-400">Baseline (little history)</span></template>
                    </td>
                    <td><span class="badge text-[11px]" :class="{'badge-green': f.recommendation.tone==='green', 'badge-amber': f.recommendation.tone==='amber', 'badge-red': f.recommendation.tone==='red', 'bg-gray-100 text-gray-600': f.recommendation.tone==='gray'}" x-text="f.recommendation.text"></span></td>
                </tr>
            </template>
            </tbody>
        </table>
    </div>
</div>

{{-- Model details --}}
<div class="card overflow-hidden fade-up delay-4" x-show="modelRows.length">
    <div class="px-6 py-4 border-b border-gray-100">
        <h3 class="font-bold text-gray-900 text-[15px]">SARIMAX Model Details</h3>
        <p class="text-[12px] text-gray-400 mt-0.5">Order chosen by AIC per fruit (weekly seasonality + annual Philippine harvest &amp; holiday features when ≥ 270 days of history). Accuracy = 1 − WAPE on the last 14 recorded days.</p>
    </div>
    <div class="overflow-x-auto">
        <table class="tbl w-full">
            <thead><tr>
                <th class="text-left">Fruit</th><th class="text-left">Order (p,d,q)(P,D,Q,s)</th><th class="text-left">MAE</th><th class="text-left">RMSE</th><th class="text-left">MAPE</th><th class="text-left">Accuracy</th><th class="text-left">Trained through</th>
            </tr></thead>
            <tbody>
            <template x-for="m in modelRows" :key="m.fruit">
                <tr>
                    <td class="font-semibold text-gray-800 text-[13px]" x-text="m.fruit"></td>
                    <td class="text-[12.5px] text-gray-600 font-mono" x-text="'(' + m.order.join(',') + ')(' + m.seasonal_order.join(',') + ')'"></td>
                    <td class="text-[12.5px] text-gray-600" x-text="m.mae + ' kg'"></td>
                    <td class="text-[12.5px] text-gray-600" x-text="m.rmse + ' kg'"></td>
                    <td class="text-[12.5px] text-gray-600" x-text="m.mape != null ? m.mape + '%' : '—'"></td>
                    <td class="text-[12.5px] font-bold text-gray-900" x-text="m.accuracy + '%'"></td>
                    <td class="text-[12.5px] text-gray-500" x-text="m.trained_through"></td>
                </tr>
            </template>
            </tbody>
        </table>
    </div>
</div>

</div>
</div>

@push('scripts')
<script>
function forecastPage() {
    const charts = {}; // Chart.js instances (kept out of Alpine's reactive state)
    return {
        loading: true, running: false, hasForecast: false, message: '', messageOk: true,
        run: null, summary: {}, daily: [], lastPeriod: [], lastPeriodQty: [], lastPeriodByFruit: {}, perFruitDaily: {},
        fruits: [], weather: {}, modelRows: [], modelDetailsWarning: false, insights: [], referenceEnd: null,
        selectedFruit: 'all', chartMetric: 'revenue', showBand: true,

        weatherLabel(day) {
            const condition = String(day.condition || '').toLowerCase();
            if (['rain', 'drizzle', 'thunderstorm', 'sleet'].some(word => condition.includes(word))) return 'Rainy';
            if (['clear', 'sun'].some(word => condition.includes(word))) return 'Sunny';
            if (condition) return 'Cloudy';

            return Number(day.rainfall) >= 1 ? 'Rainy' : 'Cloudy';
        },

        weatherTone(day) {
            return {
                Rainy: 'text-blue-600',
                Cloudy: 'text-gray-500',
                Sunny: 'text-amber-600',
            }[this.weatherLabel(day)];
        },

        async load() {
            this.loading = true;
            try {
                const res = await fetch('/api/forecast/data').then(r => r.json());
                this.run = res.run;
                this.weather = res.weather || {};
                this.hasForecast = res.has_forecast;
                if (res.has_forecast) {
                    this.summary = res.summary;
                    const weatherByDate = new Map((this.weather.forecast || []).map(day => [day.date, day]));
                    this.daily = res.daily.map(day => ({
                        ...day,
                        condition: weatherByDate.get(day.date)?.condition || null,
                    }));
                    this.lastPeriod = res.last_period || [];
                    this.lastPeriodQty = res.last_period_qty || [];
                    this.lastPeriodByFruit = res.last_period_by_fruit || {};
                    this.perFruitDaily = res.per_fruit_daily || {};
                    this.fruits = res.fruits;
                    if (this.selectedFruit !== 'all' && !this.fruits.some(f => f.fruit === this.selectedFruit)) {
                        this.selectedFruit = 'all';
                    }
                    this.insights = res.insights || [];
                    this.referenceEnd = res.reference_end || null;
                    const perFruit = res.run?.metrics?.per_fruit || {};
                    this.modelRows = Object.entries(perFruit).map(([fruit, m]) => {
                        const forecast = this.fruits.find(item => item.fruit === fruit);
                        const demandScale = Math.max(Number(forecast?.current_per_day) || 0, Number(forecast?.predicted_per_day) || 0, 1);
                        const coefficients = m.weather_coefficients || {};
                        const pvalues = m.weather_pvalues || {};
                        const validMetrics = [m.mae, m.rmse, m.accuracy].every(value => Number.isFinite(Number(value)));
                        const validWeather = ['temperature', 'humidity', 'rainfall'].every(key =>
                            Number.isFinite(Number(coefficients[key]))
                            && Math.abs(Number(coefficients[key])) <= demandScale * 100
                            && Number.isFinite(Number(pvalues[key]))
                            && Number(pvalues[key]) >= 0
                            && Number(pvalues[key]) <= 1
                        );

                        return { fruit, ...m, diagnostics_valid: validMetrics && validWeather
                            && Number(m.mae) <= demandScale * 100 && Number(m.rmse) <= demandScale * 100 };
                    });
                    this.modelDetailsWarning = this.modelRows.some(model => !model.diagnostics_valid);
                }
            } catch (e) {
                this.message = 'Failed to load forecast: ' + e.message; this.messageOk = false;
            }
            this.loading = false;
            if (this.hasForecast) this.$nextTick(() => this.drawCharts());
        },

        async retrain() {
            this.running = true; this.message = '';
            try {
                const res = await fetch('/api/ml/run', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: JSON.stringify({ model: 'sales' }),
                }).then(r => r.json());
                this.messageOk = res.success;
                this.message = res.success ? 'Forecast updated with the latest sales; weather outlook refreshed.' : (res.message || 'Training failed');
                await this.load();
            } catch (e) {
                this.message = 'Training failed: ' + e.message; this.messageOk = false;
            }
            this.running = false;
        },

        drawLineChart() {
            const canvas = document.getElementById('forecastLineChart');
            if (!canvas) return;
            if (charts.line) {
                charts.line.destroy();
                charts.line = null;
            }
            Chart.getChart(canvas)?.destroy();

            const isAll = this.selectedFruit === 'all';
            const rows = isAll ? this.daily : (this.perFruitDaily[this.selectedFruit] || []);
            const rawActuals = isAll
                ? (this.chartMetric === 'revenue' ? this.lastPeriod : this.lastPeriodQty)
                : (this.lastPeriodByFruit[this.selectedFruit]?.[this.chartMetric] || []);
            const actuals = rows.map((_, i) => Number(rawActuals[i] ?? 0));

            const labels = rows.map(d => String(d.label));
            const isRev = this.chartMetric === 'revenue';
            const pred = rows.map(d => Number(isRev ? d.revenue : d.qty) || 0);
            const lo = rows.map(d => Number(isRev ? d.revenue_lower : d.qty_lower) || 0);
            const hi = rows.map(d => Number(isRev ? d.revenue_upper : d.qty_upper) || 0);
            const gc = 'rgba(124,58,237,.06)';
            const fmtTick = v => isRev
                ? '₱' + (v >= 1000 ? (v / 1000).toFixed(v >= 10000 ? 0 : 1) + 'k' : v)
                : Number(v).toLocaleString('en-PH', { maximumFractionDigits: 0 }) + ' kg';
            const fmtVal = v => isRev ? this.peso(v) : (this.num(v) + ' kg');

            const datasets = [];
            if (this.showBand && rows.length) {
                datasets.push(
                    {
                        type: 'line',
                        label: '95% confidence range',
                        data: hi,
                        borderColor: 'rgba(124,58,237,0.18)',
                        backgroundColor: 'rgba(124,58,237,0.12)',
                        borderWidth: 0,
                        fill: '+1',
                        tension: 0.22,
                        pointRadius: 0,
                        pointHitRadius: 0,
                        order: 2,
                    },
                    {
                        type: 'line',
                        label: '_lower_hidden',
                        data: lo,
                        borderColor: 'transparent',
                        borderWidth: 0,
                        fill: false,
                        tension: 0.22,
                        pointRadius: 0,
                        pointHitRadius: 0,
                        order: 2,
                    }
                );
            }

            datasets.push(
                {
                    type: 'line',
                    label: 'Predicted',
                    data: pred,
                    borderColor: '#7C3AED',
                    backgroundColor: '#7C3AED',
                    borderWidth: 2.75,
                    fill: false,
                    tension: 0.22,
                    pointBackgroundColor: '#7C3AED',
                    pointBorderColor: '#FFFFFF',
                    pointBorderWidth: 1.5,
                    pointRadius: 4,
                    pointHoverRadius: 7,
                    order: 1,
                },
                {
                    type: 'bar',
                    label: 'Last recorded ' + rows.length + ' days',
                    data: actuals,
                    backgroundColor: 'rgba(148,163,184,0.34)',
                    hoverBackgroundColor: 'rgba(148,163,184,0.52)',
                    borderColor: 'rgba(100,116,139,0.55)',
                    borderWidth: 1,
                    borderRadius: 6,
                    barPercentage: 0.55,
                    categoryPercentage: 0.72,
                    order: 3,
                }
            );

            charts.line = new Chart(canvas, {
                type: 'bar',
                data: { labels, datasets },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            labels: {
                                usePointStyle: true,
                                boxWidth: 10,
                                font: { size: 11 },
                                filter: item => !item.text.startsWith('_'),
                            },
                        },
                        tooltip: {
                            backgroundColor: 'rgba(17,24,39,0.92)',
                            padding: 10,
                            cornerRadius: 8,
                            filter: item => !item.dataset.label.startsWith('_'),
                            callbacks: {
                                label: ctx => {
                                    const i = ctx.dataIndex;
                                    if (ctx.dataset.label === '95% confidence range') {
                                        return ' 95% range: ' + fmtVal(lo[i]) + ' – ' + fmtVal(hi[i]);
                                    }
                                    if (ctx.dataset.label === 'Predicted') {
                                        const base = Number(actuals[i] || 0);
                                        const diff = base > 0 ? ((pred[i] - base) / base * 100) : null;
                                        const pct = diff == null ? '' : ' (' + (diff >= 0 ? '+' : '') + diff.toFixed(1) + '%)';
                                        return ' Predicted: ' + fmtVal(pred[i]) + pct;
                                    }
                                    return ' ' + ctx.dataset.label + ': ' + fmtVal(ctx.parsed.y);
                                },
                            },
                        },
                    },
                    scales: {
                        x: { grid: { display: false }, ticks: { font: { size: 11 }, color: '#6B7280' } },
                        y: { beginAtZero: true, grid: { color: gc }, border: { display: false }, ticks: { font: { size: 10.5 }, color: '#9CA3AF', callback: fmtTick } },
                    },
                },
            });
        },

        drawCharts() {
            Object.values(charts).forEach(c => c && c.destroy());
            Object.keys(charts).forEach(k => delete charts[k]);
            this.drawLineChart();

            const barCanvas = document.getElementById('forecastBarChart');
            if (!barCanvas) return;
            Chart.getChart(barCanvas)?.destroy();
            const gc = 'rgba(124,58,237,.06)';
            const palette = ['#7C3AED','#10B981','#3B82F6','#8B5CF6','#EC4899','#F59E0B','#14B8A6','#EF4444','#6366F1','#84CC16'];
            charts.bar = new Chart(barCanvas, { type: 'bar', data: { labels: this.fruits.map(f => f.fruit), datasets: [
                { label: 'Last 7 days (kg/day)', data: this.fruits.map(f => Number(f.current_per_day) || 0), backgroundColor: 'rgba(156,163,175,.5)', borderRadius: 6 },
                { label: 'Predicted (kg/day)', data: this.fruits.map(f => Number(f.predicted_per_day) || 0), backgroundColor: this.fruits.map((_, i) => palette[i % palette.length]), borderRadius: 6 },
            ] }, options: { responsive: true, plugins: { legend: { position: 'top', labels: { font: { size: 11 } } } },
                scales: { x: { grid: { display: false }, ticks: { font: { size: 11 }, color: '#6B7280' } }, y: { grid: { color: gc }, border: { display: false }, ticks: { font: { size: 10 }, color: '#9CA3AF', callback: v => v + ' kg' } } } } });
        },

        num(n) { return n == null ? '—' : Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 }); },
        peso(n) { return n == null ? '—' : '₱' + Number(n).toLocaleString('en-PH', { maximumFractionDigits: 0 }); },
        fmtDate(iso) { return new Date(iso).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }); },
        fmtDay(ymd) { return new Date(ymd + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric', year: 'numeric' }); },
        weatherIcon(c) { return ({ Clear: '☀️', Clouds: '⛅', Rain: '🌧️', Drizzle: '🌦️', Thunderstorm: '⛈️', Fog: '🌫️', Mist: '🌫️' })[c] || '🌡️'; },
        insightIcon(t) { return ({ sales: '📈', weather: '🌦️', stock: '📦', data: 'ℹ️' })[t] || '💡'; },
        insightClass(tone) {
            return ({ violet: 'bg-violet-50 border-violet-100', blue: 'bg-blue-50 border-blue-100', red: 'bg-red-50 border-red-100',
                      amber: 'bg-amber-50 border-amber-100', green: 'bg-green-50 border-green-100' })[tone] || 'bg-gray-50 border-gray-100';
        },
    };
}
</script>
@endpush
</x-app-layout>
