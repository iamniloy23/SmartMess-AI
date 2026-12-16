from datetime import date, timedelta

import pytest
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

def test_health():
    from app import health

    assert health()["ok"] is True


def test_receipt_parser_extracts_shop_date_items_and_total():
    from app import parse_receipt_text

    text = """
    NILoy Grocery Store
    Date: 16/12/2026
    Rice 2kg 140.00
    Eggs 1 dozen 150.00
    Cooking Oil 1L 190.00
    Grand Total 480.00
    """
    result = parse_receipt_text(text)
    assert result["merchant"] == "NILoy Grocery Store"
    assert result["purchase_date"] == "2026-12-16"
    assert result["total_amount"] == 480.0
    assert [item["name"] for item in result["items"]] == [
        "Rice 2kg",
        "Eggs 1 dozen",
        "Cooking Oil 1L",
    ]


def test_receipt_parser_normalizes_bengali_digits_and_total():
    from app import parse_receipt_text

    result = parse_receipt_text("মুদির দোকান\\nতারিখ: 16/12/2026\\nচাল 2 কেজি ৫৫০.০০\\nসর্বমোট ৫৫০.০০")
    assert result["total_amount"] == 550.0
    assert result["purchase_date"] == "2026-12-16"


def test_receipt_scan_requires_internal_token(monkeypatch):
    from fastapi import HTTPException
    from app import ReceiptScanRequest, scan_receipt

    monkeypatch.setenv("AI_SERVICE_TOKEN", "unit-test-token")
    payload = ReceiptScanRequest(
        image_base64="a" * 40,
        mime_type="image/jpeg",
    )
    with pytest.raises(HTTPException) as error:
        scan_receipt(payload, authorization="Bearer wrong-token")
    assert error.value.status_code == 403


def test_receipt_scan_rejects_invalid_base64(monkeypatch):
    from fastapi import HTTPException
    from app import ReceiptScanRequest, scan_receipt

    monkeypatch.setenv("AI_SERVICE_TOKEN", "unit-test-token")
    payload = ReceiptScanRequest(
        image_base64="not-valid-base64-data" * 4,
        mime_type="image/jpeg",
    )
    with pytest.raises(HTTPException) as error:
        scan_receipt(payload, authorization="Bearer unit-test-token")
    assert error.value.status_code == 422
