"""SARIMA sales forecast.

For each fruit, models daily kg sold as a seasonal ARIMA process (weekly
seasonality, s=7) on sales history alone:

    sales_t = SARIMA(p,d,q)(P,D,Q,7)

Weather is NOT a model input, so no historical weather is needed (the vendor
evaluation found no reliable weather effect on daily sales). The weather
forecast for the coming days (if any is stored) is only copied next to each
forecast row so the Forecast page can show it side by side and derive insights.

Pre-train + live updates: each fruit's model is fitted on its full sales
history (including the vendor's imported 2020-2024 logbook) and saved under
storage/app/ml/sarimax/. Every run applies the saved parameters to the latest
sales without re-estimating them (a Kalman filter pass, takes seconds), so
sales logged in the app move the forecast straight away. Only the order,
estimated parameters are saved (JSON), not pickled objects. Parameters are
re-estimated only when a fruit has no saved model or with --refit (scheduled
weekly): the order is picked by AIC from a small candidate grid, accuracy is
measured on the last HOLDOUT_DAYS recorded days, then the model is refit on all
history.

Days with no sales of any fruit (store closed, or nothing logged, such as the
gap between the logbook and live use) are missing values, not zeros. A fruit
with no sales on a day other fruits sold counts as 0.

Usage: python ml/sales_forecast.py [--horizon 7] [--refit]
"""
import argparse
import json
import os
import warnings
from concurrent.futures import ProcessPoolExecutor
from datetime import datetime

# one BLAS thread per worker process; fruits are refit in parallel
for _var in ("OPENBLAS_NUM_THREADS", "MKL_NUM_THREADS", "OMP_NUM_THREADS"):
    os.environ.setdefault(_var, "1")

import numpy as np
import pandas as pd
from statsmodels.tools.sm_exceptions import ConvergenceWarning
from statsmodels.tsa.statespace.sarimax import SARIMAX

from common import (MODEL_DIR, WEATHER_COLS, connect, emit, fail, load_weather, local_today, query_df,
                    save_run, to_local_date, weather_for)

warnings.simplefilter("ignore", ConvergenceWarning)
warnings.simplefilter("ignore", UserWarning)
warnings.simplefilter("ignore", RuntimeWarning)

MIN_HISTORY_DAYS = 28
MIN_SALES_DAYS = 10
MIN_ANNUAL_SEASONALITY_DAYS = 270
HOLDOUT_DAYS = 14
STALE_AFTER_DAYS = 7  # note in the forecast when no sales were logged for this long
FEATURE_VERSION = 2
ORDERS = [(1, 0, 1), (2, 0, 1), (1, 1, 1)]
SEASONAL_ORDERS = [(1, 0, 1, 7), (0, 1, 1, 7)]
SARIMAX_DIR = MODEL_DIR / "sarimax"


def build_exog(dates):
    """Annual tropical-harvest Fourier waves + Philippine peak holiday indicator."""
    idx = pd.DatetimeIndex(dates)
    doy = idx.day_of_year.to_numpy(dtype=float)
    month = idx.month.to_numpy()
    day = idx.day.to_numpy()
    ph_peak = (
        ((month == 12) & (day >= 20))
        | ((month == 1) & (day <= 2))
        | ((month == 10) & (day >= 30))
        | ((month == 11) & (day <= 2))
    ).astype(float)
    return pd.DataFrame({
        "sin1": np.sin(2.0 * np.pi * doy / 365.25),
        "cos1": np.cos(2.0 * np.pi * doy / 365.25),
        "sin2": np.sin(4.0 * np.pi * doy / 365.25),
        "cos2": np.cos(4.0 * np.pi * doy / 365.25),
        "ph_peak": ph_peak,
    }, index=idx)


def load_sales(conn):
    df = query_df(conn, """
        SELECT si.inventory_item_id, ii.name, ii.price_per_unit, st.created_at, si.quantity,
               'real' AS data_source
        FROM sales_items si
        JOIN sales_transactions st ON st.id = si.sale_transaction_id
        JOIN inventory_items ii ON ii.id = si.inventory_item_id
        WHERE st.type = 'sale' AND st.status = 'completed' AND si.quantity > 0
        UNION ALL
        SELECT ds.inventory_item_id, ii.name, ii.price_per_unit, ds.sale_date AS created_at,
               ds.quantity, 'demo' AS data_source
        FROM forecast_training_samples ds
        JOIN inventory_items ii ON ii.id = ds.inventory_item_id
    """)
    if df.empty:
        return df
    df["date"] = to_local_date(df["created_at"])
    return df


def daily_series(grp, open_days, history_end):
    """Daily quantity from the fruit's first sale to history_end; NaN on days nothing was sold at all."""
    daily = grp.groupby("date")["quantity"].sum()
    series = daily.reindex(pd.date_range(daily.index.min(), history_end, freq="D"))
    series[series.isna() & series.index.isin(open_days)] = 0.0
    return series.astype(float)


def has_enough_history(series):
    return series.notna().sum() >= MIN_HISTORY_DAYS + HOLDOUT_DAYS and (series > 0).sum() >= MIN_SALES_DAYS


def build_model(y, order, seasonal_order, exog=None):
    return SARIMAX(
        y, exog=exog, order=tuple(order), seasonal_order=tuple(seasonal_order),
        trend="c" if order[1] == 0 and seasonal_order[1] == 0 else "n",
        enforce_stationarity=False, enforce_invertibility=False,
    )


def fit(y, order, seasonal_order, exog=None):
    return build_model(y, order, seasonal_order, exog=exog).fit(disp=False, maxiter=200)


def select_order(y, exog=None):
    """Lowest-AIC candidate; returns (order, seasonal_order, fitted results)."""
    best = None
    for order in ORDERS:
        for seasonal in SEASONAL_ORDERS:
            try:
                res = fit(y, order, seasonal, exog=exog)
            except Exception:
                continue
            if not np.isfinite(res.params).all():
                continue
            if not res.mle_retvals.get("converged", True):
                continue
            if np.isfinite(res.aic) and (best is None or res.aic < best[2].aic):
                best = (order, seasonal, res)
    if best is None:
        raise RuntimeError("no SARIMA order converged")
    return best


def evaluate(res, y, test_days, exog=None):
    """Score a fit (trained before test_days) on the holdout days; gap days in between are skipped."""
    horizon = y.index[(y.index >= test_days[0]) & (y.index <= test_days[-1])]
    fc_exog = exog.loc[horizon] if exog is not None else None
    fc = res.get_forecast(len(horizon), exog=fc_exog)
    raw_pred = pd.Series(fc.predicted_mean.to_numpy(), index=horizon).loc[test_days].to_numpy()
    if not np.isfinite(raw_pred).all():
        raise ValueError("SARIMA produced non-finite holdout predictions")
    pred = np.clip(raw_pred, 0, None)
    actual = y.loc[test_days].to_numpy()

    err = actual - pred
    mae = float(np.mean(np.abs(err)))
    rmse = float(np.sqrt(np.mean(err ** 2)))
    # Weighted APE: robust when some days have zero sales (plain MAPE divides by zero)
    wape = float(np.sum(np.abs(err)) / max(np.sum(actual), 1e-9))
    nonzero = actual > 0
    mape = float(np.mean(np.abs(err[nonzero] / actual[nonzero])) * 100) if nonzero.any() else None
    accuracy = max(0.0, min(100.0, (1 - wape) * 100))
    metrics = {"mae": mae, "rmse": rmse, "mape": mape, "wape": wape * 100, "accuracy": accuracy}
    if not np.isfinite([value for value in metrics.values() if value is not None]).all():
        raise ValueError("SARIMAX produced non-finite holdout metrics")

    scale = max(float(np.nanquantile(actual, 0.99)), 1.0)
    if mae > scale * 5 or rmse > scale * 10:
        raise ValueError("SARIMAX holdout errors are unstable relative to daily demand")

    return {"mae": round(mae, 3), "rmse": round(rmse, 3), "mape": None if mape is None else round(mape, 2),
            "wape": round(wape * 100, 2), "accuracy": round(accuracy, 2)}


def model_path(item_id):
    return SARIMAX_DIR / f"item_{item_id}.json"


def trim_trailing_gap(y):
    """Drop the run of missing days after the last recorded sale (fitting does not need them)."""
    last = y.last_valid_index()
    return y.loc[:last] if last is not None else y


def _fit_with_holdout(y, test_days, exog):
    train = y.index < test_days[0]
    train_exog = exog.loc[train] if exog is not None else None
    order, seasonal, res_train = select_order(y[train], exog=train_exog)
    metrics = evaluate(res_train, y, test_days, exog=exog)
    res = fit(y, order, seasonal, exog=exog)
    if not np.isfinite(res.params).all() or not res.mle_retvals.get("converged", True):
        raise ValueError("SARIMAX full-history fit did not converge to finite parameters")
    return order, seasonal, metrics, res


def refit_item(item_id, y):
    """Re-estimate one fruit's model on its full history and save it. Runs in a worker process."""
    y = trim_trailing_gap(y)
    test_days = y.dropna().index[-HOLDOUT_DAYS:]
    use_seasonality = bool(y.notna().sum() >= MIN_ANNUAL_SEASONALITY_DAYS)
    if use_seasonality:
        try:
            order, seasonal, metrics, res = _fit_with_holdout(y, test_days, build_exog(y.index))
        except Exception:
            use_seasonality = False
            order, seasonal, metrics, res = _fit_with_holdout(y, test_days, None)
    else:
        order, seasonal, metrics, res = _fit_with_holdout(y, test_days, None)

    meta = {
        "feature_version": FEATURE_VERSION,
        "uses_seasonality": use_seasonality,
        "order": list(order), "seasonal_order": list(seasonal), "aic": round(float(res.aic), 2),
        "params": {name: float(v) for name, v in res.params.items()},
        "metrics": metrics, "uses_weather": False,
        "trained_through": str(y.dropna().index[-1].date()),
        "fitted_at": datetime.now().isoformat(timespec="seconds"),
    }
    SARIMAX_DIR.mkdir(parents=True, exist_ok=True)
    model_path(item_id).write_text(json.dumps(meta, indent=2), encoding="utf-8")
    return meta


def load_model(item_id):
    path = model_path(item_id)
    if not path.exists():
        return None
    meta = json.loads(path.read_text(encoding="utf-8"))
    # Models saved by older versions without seasonal calendar features need a refit
    if meta.get("uses_weather") is not False or meta.get("feature_version") != FEATURE_VERSION:
        return None
    return meta


def valid_model(meta, series):
    """Reject missing, outdated, or numerically unstable saved fits so they are retrained."""
    try:
        if not meta or meta.get("uses_weather") is not False or meta.get("feature_version") != FEATURE_VERSION:
            return False
        if "uses_seasonality" not in meta:
            return False
        metrics = meta["metrics"]
        scale = max(float(series.quantile(0.99)), 1.0)
        metric_values = [float(metrics["mae"]), float(metrics["rmse"]), float(metrics["accuracy"])]
        if not np.isfinite(metric_values).all() or not 0 <= metric_values[2] <= 100:
            return False
        if float(metrics["mae"]) > scale * 5 or float(metrics["rmse"]) > scale * 10:
            return False
        params = np.asarray(list(meta["params"].values()), dtype=float)
        return bool(np.isfinite(params).all())
    except (KeyError, TypeError, ValueError):
        return False


def forecast_item(meta, y, future_dates):
    """Filter the latest history with the saved parameters (no re-estimation) and forecast."""
    use_seasonality = bool(meta.get("uses_seasonality"))
    exog_hist = build_exog(y.index) if use_seasonality else None
    exog_fut = build_exog(future_dates) if use_seasonality else None
    model = build_model(y, meta["order"], meta["seasonal_order"], exog=exog_hist)
    current = model.filter(pd.Series(meta["params"])[model.param_names].to_numpy())
    fc = current.get_forecast(len(future_dates), exog=exog_fut)
    pred = np.clip(fc.predicted_mean.to_numpy(), 0, None)
    ci = np.clip(fc.conf_int(alpha=0.05).to_numpy(), 0, None)
    return pred, ci[:, 0], ci[:, 1]


def baseline_item(series, future_dates):
    """Too little history for SARIMA: same-weekday average of the last 28 recorded days."""
    recent = series.dropna().iloc[-28:]
    by_dow = recent.groupby(recent.index.dayofweek).mean()
    overall = recent.mean() if len(recent) else 0.0
    mean = np.array([by_dow.get(d.dayofweek, overall) for d in future_dates], dtype=float)
    spread = recent.std() if len(recent) > 1 else overall * 0.5
    spread = 0.0 if np.isnan(spread) else spread
    return mean, np.clip(mean - 1.96 * spread, 0, None), mean + 1.96 * spread


def future_weather(weather, future_dates):
    """Stored weather forecast for the coming days, for display only. NaN where none is stored."""
    if weather.empty:
        return pd.DataFrame(index=future_dates, columns=WEATHER_COLS, dtype=float)
    return weather[WEATHER_COLS].astype(float).reindex(future_dates)


def refit_all(fruits, force):
    """Re-estimate models in parallel for fruits that need it. Returns ({item_id: meta}, {item_id: error})."""
    todo = [
        f for f in fruits
        if has_enough_history(f["series"])
        and (force or not valid_model(load_model(f["item_id"]) or {}, f["series"]))
    ]
    refitted, errors = {}, {}
    if not todo:
        return refitted, errors
    with ProcessPoolExecutor(max_workers=min(len(todo), os.cpu_count() or 1)) as pool:
        futures = {f["item_id"]: pool.submit(refit_item, f["item_id"], f["series"]) for f in todo}
        for item_id, future in futures.items():
            try:
                refitted[item_id] = future.result()
            except Exception as exc:
                errors[item_id] = f"refit failed: {exc}"
    return refitted, errors


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--horizon", type=int, default=7)
    parser.add_argument("--refit", action="store_true", help="re-estimate every fruit's parameters")
    args = parser.parse_args()

    conn = connect()
    sales = load_sales(conn)
    if sales.empty:
        save_run(conn, "SARIMAX", "skipped", message="No completed sales to train on.")
        fail("No completed sales to train on.")

    weather = load_weather(conn)  # display only; may be empty
    today = local_today()
    # Today is still in progress, so history ends yesterday and the forecast starts today
    history_end = today - pd.Timedelta(days=1)
    future_dates = pd.date_range(today, periods=args.horizon, freq="D")
    fut_weather = future_weather(weather, future_dates)

    open_days = pd.DatetimeIndex(sales["date"].unique())
    fruits = [
        {"item_id": int(item_id), "name": name, "price": float(grp["price_per_unit"].iloc[0]),
         "series": daily_series(grp, open_days, history_end)}
        for (item_id, name), grp in sales.groupby(["inventory_item_id", "name"])
    ]
    refitted, refit_errors = refit_all(fruits, args.refit)

    rows, per_fruit, skipped = [], {}, []
    for f in fruits:
        item_id, name, price, series = f["item_id"], f["name"], f["price"], f["series"]
        model_name = "SARIMAX"
        try:
            if not has_enough_history(series):
                raise ValueError(f"only {series.notna().sum()} recorded days / {(series > 0).sum()} sales days of history")
            if item_id in refit_errors:
                raise RuntimeError(refit_errors[item_id])
            meta = load_model(item_id)
            if meta is None:
                raise RuntimeError("no saved model")
            mean, lo, hi = forecast_item(meta, series, future_dates)
            accuracy = meta["metrics"]["accuracy"]
            last_sale = series.dropna().index[-1]
            per_fruit[name] = {**meta["metrics"], "order": meta["order"], "seasonal_order": meta["seasonal_order"],
                               "aic": meta["aic"], "trained_through": meta["trained_through"],
                               "fitted_at": meta["fitted_at"], "refitted": item_id in refitted,
                               "uses_seasonality": bool(meta.get("uses_seasonality")),
                               "last_recorded_day": str(last_sale.date())}
            season_tag = " + PH annual seasonality" if meta.get("uses_seasonality") else ""
            note = (f"SARIMAX{tuple(meta['order'])}x{tuple(meta['seasonal_order'])}{season_tag} AIC={meta['aic']}, "
                    f"trained through {meta['trained_through']}")
            gap = (history_end - last_sale).days
            if gap >= STALE_AFTER_DAYS:
                note += f"; no sales recorded since {last_sale.date()} ({gap} days), so intervals stay wide until new sales are logged"
        except Exception as exc:
            model_name = "Baseline"
            mean, lo, hi = baseline_item(series, future_dates)
            accuracy = 0
            note = f"Weekday average (SARIMA not used: {exc})"
            skipped.append({"fruit": name, "reason": str(exc)})

        historical_limit = max(float(series.quantile(0.99)) * 3, float(series.mean()) * 5, 1.0)
        database_limit = min(99_999_999.99, 9_999_999_999.99 / price) if price > 0 else 99_999_999.99
        forecast_limit = min(historical_limit, database_limit)
        if np.any(mean > forecast_limit) or np.any(lo > forecast_limit) or np.any(hi > forecast_limit):
            note += "; extreme predictions bounded to historical demand"
            mean = np.clip(mean, 0, forecast_limit)
            lo = np.clip(lo, 0, forecast_limit)
            hi = np.clip(hi, 0, forecast_limit)

        lo = np.minimum(lo, mean)
        hi = np.maximum(hi, mean)

        for i, d in enumerate(future_dates):
            w = fut_weather.iloc[i]
            rows.append((
                item_id, name, d.date(), round(float(mean[i]), 2), round(float(lo[i]), 2), round(float(hi[i]), 2),
                round(float(mean[i]) * price, 2), accuracy,
                None if pd.isna(w.get("temperature")) else round(float(w["temperature"]), 2),
                None if pd.isna(w.get("humidity")) else round(float(w["humidity"]), 2),
                None if pd.isna(w.get("rainfall")) else round(float(w["rainfall"]), 2),
                model_name, note,
            ))

    now = datetime.now()
    cur = conn.cursor()
    cur.execute("DELETE FROM ai_forecasts WHERE forecast_date >= %s", (today.date(),))
    cur.executemany(
        "INSERT INTO ai_forecasts (inventory_item_id, fruit_name, forecast_date, predicted_sales_qty, lower_bound, "
        "upper_bound, predicted_revenue, forecast_accuracy, temperature, humidity, rainfall, model, notes, created_at, updated_at) "
        "VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)",
        [r + (now, now) for r in rows],
    )
    conn.commit()
    cur.close()

    accuracies = [m["accuracy"] for m in per_fruit.values()]
    source_counts = sales["data_source"].value_counts()
    summary = {
        "horizon_days": args.horizon,
        "fruits_modeled": len(per_fruit),
        "fruits_baseline": len(skipped),
        "fruits_refitted": len(refitted),
        "overall_accuracy": round(float(np.mean(accuracies)), 2) if accuracies else None,
        "mean_mae": round(float(np.mean([m["mae"] for m in per_fruit.values()])), 3) if per_fruit else None,
        "mean_rmse": round(float(np.mean([m["rmse"] for m in per_fruit.values()])), 3) if per_fruit else None,
        "real_training_rows": int(source_counts.get("real", 0)),
        "demo_training_rows": int(source_counts.get("demo", 0)),
        "per_fruit": per_fruit,
        "baseline": skipped,
    }
    status = "success" if per_fruit else "skipped"
    save_run(conn, "SARIMAX", status, training_rows=len(sales), metrics=summary,
             message=None if per_fruit else "Not enough history for SARIMAX; used weekday averages.")
    conn.close()
    emit({"success": True, "model": "SARIMAX", **summary})


if __name__ == "__main__":
    try:
        main()
    except SystemExit:
        raise
    except Exception as exc:
        fail(f"{type(exc).__name__}: {exc}")
