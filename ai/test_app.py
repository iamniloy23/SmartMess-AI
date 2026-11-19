from datetime import date, timedelta
from app import ForecastRequest, HistoricalRecord, make_forecast


def test_no_history_returns_planned_count():
    result = make_forecast(ForecastRequest(target_date=date(2026, 11, 9), meal_type="lunch", planned_count=25, active_members=30))
    assert result["predicted_count"] == 25
    assert result["decision_support_only"] is True


def test_history_uses_show_up_ratio():
    target = date(2026, 11, 9)  # Monday
    history = [
        HistoricalRecord(meal_date=target - timedelta(days=7 * n), meal_type="lunch", planned_count=20, actual_count=18, active_members=25)
        for n in range(1, 4)
    ]
    result = make_forecast(ForecastRequest(target_date=target, meal_type="lunch", planned_count=25, active_members=30, history=history))
    assert result["predicted_count"] == 23
    assert result["model_label"] == "weekday show-up baseline"
