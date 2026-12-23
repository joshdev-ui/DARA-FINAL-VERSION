"""
forecast.py — the DARA AI module (XGBoost multi-month demand forecasting).

Reads the monthly_item_demand view, combines leak-free item baselines and lag
history with Bohol & Tagbilaran City celebration seasonality (May Fiesta Month,
July Sandugo Festival, December Christmas, graduations, weddings, weekend
density, and dry/rainy season), and predicts demand for the next 3 months
(current month in progress + next 2 months) with P15–P85 confidence ranges and
a confirmed-reservation floor. Predictions land in the demand_forecasts table
where the PHP admin dashboard and Ask AI read them.

Run by hand:   python ai/forecast.py
Run from web:  the "Update" button on the admin dashboard.

Credentials come from config.php (single source of truth — no duplicates).
"""

import calendar
import json
import math
import os
import re
import sys
from datetime import date, datetime, timezone
from pathlib import Path
from urllib.parse import parse_qs, unquote, urlparse

import numpy as np
import psycopg2
import xgboost
from xgboost import XGBRegressor

FORECAST_HORIZON = 3  # current month in progress + next 2 months

# ---- Bohol & Tagbilaran City seasonal celebration calendar -------------------
# intensity: relative event-rental demand index (1.0 = normal baseline month)
# is_fiesta_peak: 1 for major Tagbilaran/Bohol surge months (May, July, Dec)
# is_dry_season: 1 for PAGASA Bohol dry season / Amihan (Dec–May), 0 for Habagat (Jun–Nov)
BOHOL_SEASON_CALENDAR = {
    1:  {"intensity": 0.75, "is_fiesta_peak": 0, "is_dry_season": 1, "tier": "Low",
         "label": "Post-Holiday Lull",
         "highlights": "Post-holiday budget recovery; mild Sinulog spillover mid-month."},
    2:  {"intensity": 1.05, "is_fiesta_peak": 0, "is_dry_season": 1, "tier": "Moderate",
         "label": "Valentine's & School Fairs",
         "highlights": "Valentine's gatherings, Chinese New Year, and local school fairs."},
    3:  {"intensity": 1.05, "is_fiesta_peak": 0, "is_dry_season": 1, "tier": "Moderate",
         "label": "Graduation & Moving-Up Season",
         "highlights": "School graduations, moving-up ceremonies, and early summer events."},
    4:  {"intensity": 1.30, "is_fiesta_peak": 0, "is_dry_season": 1, "tier": "High",
         "label": "Holy Week & Summer Reunions",
         "highlights": "Holy Week family reunions, late graduations, dry-season weddings, and early fiesta prep."},
    5:  {"intensity": 1.55, "is_fiesta_peak": 1, "is_dry_season": 1, "tier": "Very High",
         "label": "Bohol Fiesta Month & Tagbilaran City Fiesta",
         "highlights": "Tagbilaran City Fiesta (May 1 — St. Joseph the Worker), Tigum Bol-anon town & barangay fiestas all month, and Flores de Mayo."},
    6:  {"intensity": 1.15, "is_fiesta_peak": 0, "is_dry_season": 0, "tier": "Moderate-High",
         "label": "Wedding Season & School Opening",
         "highlights": "June weddings and barangay/school opening assemblies."},
    7:  {"intensity": 1.25, "is_fiesta_peak": 1, "is_dry_season": 0, "tier": "High",
         "label": "Sandugo Festival & Bohol Day",
         "highlights": "Tagbilaran's month-long Sandugo Festival, Bohol Day (July 22), trade fairs, and homecoming events."},
    8:  {"intensity": 0.80, "is_fiesta_peak": 0, "is_dry_season": 0, "tier": "Low",
         "label": "Habagat Rainy Lull",
         "highlights": "Rainy-season slowdown; outdoor events dip while tent cover rentals stay relevant."},
    9:  {"intensity": 0.80, "is_fiesta_peak": 0, "is_dry_season": 0, "tier": "Low",
         "label": "Rainy Season Baseline",
         "highlights": "Quiet rainy-season stretch ahead of Q4 events."},
    10: {"intensity": 0.90, "is_fiesta_peak": 0, "is_dry_season": 0, "tier": "Normal",
         "label": "Early Q4 & Select Town Fiestas",
         "highlights": "Select barangay/town fiestas and early Q4 corporate planning."},
    11: {"intensity": 1.05, "is_fiesta_peak": 0, "is_dry_season": 0, "tier": "Moderate",
         "label": "Undas & Pre-Christmas Prep",
         "highlights": "All Saints'/All Souls' Day family gatherings and early upholstery home-refresh bookings."},
    12: {"intensity": 1.90, "is_fiesta_peak": 1, "is_dry_season": 1, "tier": "Peak",
         "label": "Christmas & Holiday Party Season",
         "highlights": "Simbang Gabi, corporate & barangay Christmas parties, homecoming reunions, and New Year's Eve."},
}


def add_months(d: date, offset: int) -> date:
    """Return the first day of the month offset months from d."""
    total = d.year * 12 + (d.month - 1) + offset
    return date(total // 12, (total % 12) + 1, 1)


def weekend_days(year: int, month: int) -> int:
    """Count Saturdays and Sundays in a given calendar month (8..10)."""
    return sum(
        1
        for week in calendar.monthcalendar(year, month)
        for idx, day_num in enumerate(week)
        if day_num != 0 and idx in (5, 6)
    )


# ---- database credentials (env vars first for cloud, config.php locally) -----
config = Path(__file__).resolve().parent.parent / "config.php"
text = config.read_text(encoding="utf-8") if config.exists() else ""

db_url = os.environ.get("DATABASE_URL", "").strip()
db_parts = urlparse(db_url) if db_url else None
db_query = parse_qs(db_parts.query) if db_parts and db_parts.query else {}


def cfg(key: str, default: str = "") -> str:
    env_val = os.environ.get(key, "").strip()
    if env_val:
        return env_val
    if db_parts:
        if key == "DB_HOST" and db_parts.hostname:
            return db_parts.hostname
        if key == "DB_PORT" and db_parts.port:
            return str(db_parts.port)
        if key == "DB_NAME" and db_parts.path:
            return db_parts.path.lstrip("/")
        if key == "DB_USER" and db_parts.username:
            return unquote(db_parts.username)
        if key == "DB_PASS" and db_parts.password:
            return unquote(db_parts.password)
        if key == "DB_SSLMODE" and "sslmode" in db_query:
            return db_query["sslmode"][0]
    m = re.search(rf"define\('{key}',\s*'([^']*)'\)", text)
    if m:
        return m.group(1)
    if default != "":
        return default
    if key == "DB_SSLMODE":
        return ""
    sys.exit(f"Database config is missing {key} (set env vars or config.php)")


conn_kwargs = {
    "host": cfg("DB_HOST"),
    "port": cfg("DB_PORT", "5432"),
    "dbname": cfg("DB_NAME"),
    "user": cfg("DB_USER"),
    "password": cfg("DB_PASS"),
}
sslmode = cfg("DB_SSLMODE")
if sslmode:
    conn_kwargs["sslmode"] = sslmode

conn = psycopg2.connect(**conn_kwargs)
cur = conn.cursor()

# ---- a home for predictions (v8 extension for the AI module) ------------------
cur.execute(
    """
    CREATE TABLE IF NOT EXISTS demand_forecasts (
        id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
        item_id UUID NOT NULL REFERENCES items (id) ON DELETE CASCADE,
        month DATE NOT NULL,
        predicted_quantity NUMERIC(10,2) NOT NULL,
        actual_quantity NUMERIC(10,2),
        model_info JSONB,
        created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
        UNIQUE (item_id, month)
    )
    """
)
conn.commit()

# ---- load demand history -------------------------------------------------------
cur.execute(
    "SELECT item_id, item_name, business::text, date_trunc('month', month)::date, SUM(total_quantity) "
    "FROM monthly_item_demand GROUP BY 1, 2, 3, 4 ORDER BY 4"
)
rows = cur.fetchall()
if len(rows) < 12:
    sys.exit(f"Too little history to train ({len(rows)} month-item rows); run generate_history.php first.")

items = []          # [item_id] in stable order
series = {}         # item_id -> {month_date: qty}
names = {}
businesses = {}     # item_id -> 'rental' | 'upholstery'
for item_id, name, business, month, qty in rows:
    if item_id not in names:
        names[item_id] = name
        businesses[item_id] = business or "rental"
        items.append(item_id)
    series.setdefault(item_id, {})[month] = float(qty)

months = sorted({m for s in series.values() for m in s})
# train only on COMPLETED months — the current month is still accumulating
today = date.today()
month_start = date(today.year, today.month, 1)
months = [m for m in months if m < month_start]
forecast_months = [add_months(month_start, step) for step in range(FORECAST_HORIZON)]

# ---- load confirmed / active reservations across the forecast horizon ----------
booked_map = {}  # (item_id, month_date) -> booked_qty
try:
    cur.execute(
        """
        SELECT ri.item_id, date_trunc('month', r.start_date)::date AS m,
               COALESCE(SUM(ri.quantity), 0)::float AS booked_qty
          FROM reservation_items ri
          JOIN reservations r ON r.id = ri.reservation_id
         WHERE r.status IN ('pending', 'approved', 'completed')
           AND r.start_date >= %s
           AND r.start_date <  %s
         GROUP BY 1, 2
        """,
        (forecast_months[0], add_months(forecast_months[-1], 1)),
    )
    for b_item_id, b_month, b_qty in cur.fetchall():
        booked_map[(b_item_id, b_month)] = float(b_qty)
except Exception:
    conn.rollback()


def month_features(m: date, idx: int) -> dict:
    cal = BOHOL_SEASON_CALENDAR[m.month]
    return {
        "month_idx": idx,
        "month_num": m.month,
        "sin_month": round(math.sin(2 * math.pi * m.month / 12), 4),
        "cos_month": round(math.cos(2 * math.pi * m.month / 12), 4),
        "bohol_event_index": cal["intensity"],
        "is_fiesta_peak": cal["is_fiesta_peak"],
        "is_dry_season": cal["is_dry_season"],
        "weekend_count": weekend_days(m.year, m.month),
    }


def lags_for(item_id, m_i: int, target_m: date, work_series: dict, work_months: list):
    """lag1..3, same-month-last-year lag_12, and trailing 3-month mean."""
    s = work_series[item_id]
    l1 = s.get(work_months[m_i - 1], 0.0) if m_i >= 1 else 0.0
    l2 = s.get(work_months[m_i - 2], 0.0) if m_i >= 2 else 0.0
    l3 = s.get(work_months[m_i - 3], 0.0) if m_i >= 3 else 0.0
    roll = round((l1 + l2 + l3) / 3, 2)
    prev_year_m = date(target_m.year - 1, target_m.month, 1)
    l12 = s.get(prev_year_m, roll)
    return l1, l2, l3, l12, roll


def item_stats(item_id, m_i: int, work_series: dict, work_months: list):
    """Leak-free expanding item baseline mean and volatility using only months before m_i."""
    s = work_series[item_id]
    past = [s.get(work_months[k], 0.0) for k in range(m_i)]
    if not past:
        return 0.0, 0.0
    mean_v = sum(past) / len(past)
    var_v = sum((v - mean_v) ** 2 for v in past) / len(past)
    return round(mean_v, 2), round(math.sqrt(var_v), 2)


def build_row(item_id, m: date, m_i: int, work_series: dict, work_months: list) -> list:
    f = month_features(m, m_i)
    l1, l2, l3, l12, roll = lags_for(item_id, m_i, m, work_series, work_months)
    hist_mean, hist_std = item_stats(item_id, m_i, work_series, work_months)
    is_rental = 1 if businesses.get(item_id) == "rental" else 0
    return [
        f["month_idx"],
        f["month_num"],
        f["sin_month"],
        f["cos_month"],
        f["bohol_event_index"],
        f["is_fiesta_peak"],
        f["is_dry_season"],
        f["weekend_count"],
        l1,
        l2,
        l3,
        l12,
        roll,
        is_rental,
        hist_mean,
        hist_std,
    ]


FEATURE_LIST = [
    "month_idx", "month_num", "sin_month", "cos_month",
    "bohol_event_index", "is_fiesta_peak", "is_dry_season", "weekend_count",
    "lag_1", "lag_2", "lag_3", "lag_12", "roll_3",
    "is_rental", "item_hist_mean", "item_hist_std",
]

# ---- build the training rows (ordered chronologically by month) ----------------
X, y = [], []
for m_i in range(3, len(months)):  # need 3 months of lags
    for item_id in items:
        X.append(build_row(item_id, months[m_i], m_i, series, months))
        y.append(series[item_id].get(months[m_i], 0.0))

if len(X) < 20:
    sys.exit(f"Not enough training rows ({len(X)}).")

holdout_months = min(3, max(1, (len(months) - 3) - 1))
HOLDOUT = holdout_months * len(items)  # last N completed months across all items for honest evaluation
params = dict(
    n_estimators=400, max_depth=3, learning_rate=0.05,
    subsample=0.9, colsample_bytree=0.9, min_child_weight=2,
    objective="reg:squarederror", eval_metric="mae", random_state=42,
)

# Train on log(1 + demand): items live at very different scales
# (chairs ~100 pcs/month, cushions ~4) and the log target lets one model
# serve them all instead of drowning the small items.
y_log = np.log1p(y)

# ---- honest evaluation on the final completed months ---------------------------
eval_model = XGBRegressor(**params)
eval_model.fit(X[:-HOLDOUT], y_log[:-HOLDOUT])
eval_pred_log = eval_model.predict(X[-HOLDOUT:])
pred_eval = np.expm1(eval_pred_log)
y_eval = y[-HOLDOUT:]
errors = [float(abs(p - a)) for p, a in zip(pred_eval, y_eval)]
mae = sum(errors) / len(errors)
wape = (
    sum(e for e, a in zip(errors, y_eval) if a > 0)
    / max(1e-9, sum(a for a in y_eval if a > 0))
) * 100
log_residuals = y_log[-HOLDOUT:] - eval_pred_log

# ---- final expected + quantile (P15 / P85) models on ALL data ------------------
model = XGBRegressor(**params)
model.fit(X, y_log)

low_model = None
high_model = None
fallback_log_band = None
try:
    q_params = {k: v for k, v in params.items() if k not in ("objective", "eval_metric")}
    low_model = XGBRegressor(**q_params, objective="reg:quantileerror", quantile_alpha=0.15)
    high_model = XGBRegressor(**q_params, objective="reg:quantileerror", quantile_alpha=0.85)
    low_model.fit(X, y_log)
    high_model.fit(X, y_log)
except Exception:
    q_lo = float(np.quantile(log_residuals, 0.15)) if len(log_residuals) else -0.25
    q_hi = float(np.quantile(log_residuals, 0.85)) if len(log_residuals) else 0.25
    fallback_log_band = (q_lo, q_hi)

FEATURE_NAMES = {f"f{i}": n for i, n in enumerate(FEATURE_LIST)}
importance = model.get_booster().get_score(importance_type="gain")
top_features = {
    FEATURE_NAMES.get(k, k): round(float(v), 1)
    for k, v in sorted(importance.items(), key=lambda kv: -kv[1])[:6]
}

# ---- recursive multi-month forecast (current month + next 2 months) ------------
work_series = {iid: dict(s) for iid, s in series.items()}
work_months = list(months)
run_at_iso = datetime.now(timezone.utc).isoformat()

all_upsert_rows = []
print(f"Trained on {len(X)} item-months across {len(items)} items.")
print(f"Evaluation (last {holdout_months} months, unseen): MAE = {mae:.1f} pcs, WAPE = {wape:.1f}% (volume-weighted error)")
print(f"Top features by gain: {top_features}")

for step_idx, target_month in enumerate(forecast_months, start=1):
    t_cal = BOHOL_SEASON_CALENDAR[target_month.month]
    prior_applied_count = 0
    floor_applied_count = 0
    month_preds = []

    for item_id in items:
        xrow = [build_row(item_id, target_month, len(work_months), work_series, work_months)]
        raw_log = float(model.predict(xrow)[0])
        raw_qty = max(0.0, float(np.expm1(raw_log)))

        if low_model is not None and high_model is not None:
            raw_low = max(0.0, float(np.expm1(float(low_model.predict(xrow)[0]))))
            raw_high = max(0.0, float(np.expm1(float(high_model.predict(xrow)[0]))))
        else:
            q_lo, q_hi = fallback_log_band
            raw_low = max(0.0, float(np.expm1(raw_log + q_lo)))
            raw_high = max(0.0, float(np.expm1(raw_log + q_hi)))

        # Transparent Bohol seasonal prior: if a rental item's existing history
        # under-represents a known Tagbilaran/Bohol celebration month (e.g., July
        # Sandugo Festival or a newly added item), apply a gentle, capped uplift
        # that automatically fades out as real year-over-year orders accumulate.
        prior_mult = 1.0
        if businesses.get(item_id) == "rental" and t_cal["intensity"] > 1.0 and raw_qty > 0:
            hist_vals = [series[item_id].get(m, 0.0) for m in months if series[item_id].get(m, 0.0) > 0]
            same_m_vals = [series[item_id].get(m, 0.0) for m in months if m.month == target_month.month and series[item_id].get(m, 0.0) > 0]
            overall_avg = (sum(hist_vals) / len(hist_vals)) if hist_vals else 0.0
            same_m_avg = (sum(same_m_vals) / len(same_m_vals)) if same_m_vals else overall_avg
            if overall_avg > 0:
                observed_ratio = same_m_avg / overall_avg
                gap_ratio = t_cal["intensity"] / max(0.6, observed_ratio)
                if gap_ratio > 1.05:
                    prior_mult = min(1.30, 1.0 + 0.55 * (gap_ratio - 1.0))
                    prior_applied_count += 1

        qty = max(0.0, round(raw_qty * prior_mult))
        low_qty = max(0.0, round(min(raw_low * prior_mult, qty)))
        high_qty = max(qty, round(raw_high * prior_mult))

        # Confirmed-reservation floor: never predict less than already-booked volume
        booked_qty = round(booked_map.get((item_id, target_month), 0.0))
        booked_floor_applied = False
        if booked_qty > qty:
            qty = float(booked_qty)
            booked_floor_applied = True
            floor_applied_count += 1
        low_qty = max(low_qty, float(booked_qty)) if booked_floor_applied else min(low_qty, qty)
        high_qty = max(high_qty, qty)

        month_preds.append((item_id, names[item_id], qty, low_qty, high_qty, booked_qty, booked_floor_applied))

    # Feed predicted month into working series so next horizon step uses it for lags
    for item_id, _, qty, _, _, _, _ in month_preds:
        work_series[item_id][target_month] = float(qty)
    work_months.append(target_month)

    seasonal_context = {
        "month_name": target_month.strftime("%B"),
        "label": t_cal["label"],
        "tier": t_cal["tier"],
        "intensity": t_cal["intensity"],
        "is_fiesta_peak": bool(t_cal["is_fiesta_peak"]),
        "is_dry_season": bool(t_cal["is_dry_season"]),
        "weekend_days": weekend_days(target_month.year, target_month.month),
        "highlights": t_cal["highlights"],
        "prior_uplift_applied": prior_applied_count > 0,
    }

    for item_id, name, qty, low_qty, high_qty, booked_qty, booked_floor_applied in month_preds:
        row_info = json.dumps({
            "model": "xgboost",
            "xgboost_version": xgboost.__version__,
            "trained_rows": len(X),
            "eval_mae": round(mae, 2),
            "eval_wape_pct": round(wape, 2),
            "eval_mape_pct": round(wape, 2),  # backward-compatible alias
            "eval_holdout_months": holdout_months,
            "top_features": top_features,
            "horizon_step": step_idx,
            "horizon_months": FORECAST_HORIZON,
            "prediction_low": low_qty,
            "prediction_high": high_qty,
            "booked_qty": booked_qty,
            "booked_floor_applied": booked_floor_applied,
            "seasonal_context": seasonal_context,
            "run_at": run_at_iso,
        })
        all_upsert_rows.append((item_id, target_month, qty, row_info))

    print(
        f"\nForecast +{step_idx}/{FORECAST_HORIZON} — {target_month.strftime('%B %Y')}: "
        f"{t_cal['label']} ({t_cal['tier']}, index={t_cal['intensity']})"
    )
    if prior_applied_count > 0:
        print(f"  Seasonal prior uplift applied to {prior_applied_count} rental item(s).")
    if floor_applied_count > 0:
        print(f"  Booked-reservation floor lifted {floor_applied_count} item(s).")
    for item_id, name, qty, low_qty, high_qty, booked_qty, floored in sorted(month_preds, key=lambda p: -p[2]):
        tag = " [booked floor]" if floored else ""
        print(f"  {name:<28} {qty:>6.0f} pcs  (range: {low_qty:.0f}-{high_qty:.0f}, booked: {booked_qty:.0f}){tag}")

# ---- save: upsert predictions + backfill actuals when months pass ---------------
for item_id, target_month, qty, row_info in all_upsert_rows:
    cur.execute(
        """
        INSERT INTO demand_forecasts (item_id, month, predicted_quantity, model_info)
        VALUES (%s, %s, %s, %s)
        ON CONFLICT (item_id, month)
        DO UPDATE SET predicted_quantity = EXCLUDED.predicted_quantity,
                      model_info = EXCLUDED.model_info,
                      created_at = now()
        """,
        (item_id, target_month, qty, row_info),
    )
cur.execute(
    """
    UPDATE demand_forecasts f
       SET actual_quantity = v.qty
      FROM (SELECT item_id, date_trunc('month', month)::date AS m, SUM(total_quantity) AS qty
              FROM monthly_item_demand GROUP BY 1, 2) v
     WHERE v.item_id = f.item_id AND v.m = f.month AND f.actual_quantity IS NULL
    """
)
conn.commit()
cur.close()
conn.close()
print(f"\nSaved {len(all_upsert_rows)} predictions across {FORECAST_HORIZON} months ({forecast_months[0]} .. {forecast_months[-1]}).")
