from __future__ import annotations

from datetime import date
from typing import Literal

import numpy as np
from fastapi import FastAPI
from pydantic import BaseModel, Field
from sklearn.ensemble import RandomForestRegressor

MealType = Literal["breakfast", "lunch", "dinner"]
app = FastAPI(title="SmartMess AI Forecast Service", version="1.0.0")


class HistoricalRecord(BaseModel):
    meal_date: date
    meal_type: MealType
    planned_count: int = Field(ge=0)
    actual_count: int = Field(ge=0)
    active_members: int = Field(ge=1)


class ForecastRequest(BaseModel):
    target_date: date
    meal_type: MealType
    planned_count: int = Field(ge=0)
    active_members: int = Field(ge=1)
    history: list[HistoricalRecord] = Field(default_factory=list)


def _features(row: HistoricalRecord | ForecastRequest) -> list[float]:
    planned = float(row.planned_count)
    active = float(row.active_members)
    return [planned, active, float(row.meal_date.weekday() if isinstance(row, HistoricalRecord) else row.target_date.weekday()), planned / max(active, 1)]


def make_forecast(payload: ForecastRequest) -> dict:
    history = [r for r in payload.history if r.meal_type == payload.meal_type and r.planned_count >= 0]
    planned = payload.planned_count
    label = "baseline - limited history"
    prediction = float(planned)
    residuals: list[float] = []

    if history:
        weekday_rows = [r for r in history if r.meal_date.weekday() == payload.target_date.weekday()]
        use_rows = weekday_rows if len(weekday_rows) >= 2 else history
        planned_total = sum(r.planned_count for r in use_rows)
        actual_total = sum(r.actual_count for r in use_rows)
        show_up_ratio = actual_total / planned_total if planned_total > 0 else 1.0
        prediction = planned * show_up_ratio
        residuals = [abs(r.actual_count - r.planned_count * show_up_ratio) for r in use_rows]
        label = "weekday show-up baseline"

        # Train a small, explainable model only when there is enough history.
        if len(history) >= 15:
            x = np.asarray([_features(r) for r in history], dtype=float)
            y = np.asarray([r.actual_count for r in history], dtype=float)
            model = RandomForestRegressor(n_estimators=120, max_depth=4, random_state=42)
            model.fit(x, y)
            prediction = float(model.predict(np.asarray([_features(payload)], dtype=float))[0])
            fitted = model.predict(x)
            residuals = list(np.abs(y - fitted))
            label = "random forest - historical data"

    prediction = max(0.0, min(float(payload.active_members), prediction))
    error_margin = max(2, int(round(float(np.mean(residuals)) if residuals else max(2, planned * 0.08))))
    predicted_int = int(np.floor(prediction + 0.5))
    low = max(0, predicted_int - error_margin)
    high = min(payload.active_members, predicted_int + error_margin)
    return {
        "target_date": payload.target_date.isoformat(),
        "meal_type": payload.meal_type,
        "planned_count": planned,
        "predicted_count": predicted_int,
        "range_low": low,
        "range_high": high,
        "model_label": label,
        "history_rows": len(history),
        "decision_support_only": True,
    }


@app.get("/health")
def health() -> dict:
    return {"ok": True, "service": "smartmess-forecast"}


@app.post("/predict")
def predict(payload: ForecastRequest) -> dict:
    return make_forecast(payload)
