from datetime import date

from fastapi.testclient import TestClient

from app import (
    ForecastRequest,
    HistoricalRecord,
    app,
    make_forecast,
    parse_receipt_text,
)

client = TestClient(app)


def test_baseline_forecast():
    payload = ForecastRequest(
        target_date=date(2026, 1, 5),
        meal_type="lunch",
        planned_count=10,
        active_members=12,
        history=[
            HistoricalRecord(
                meal_date=date(2025, 12, 29),
                meal_type="lunch",
                planned_count=10,
                actual_count=8,
                active_members=12,
            ),
            HistoricalRecord(
                meal_date=date(2025, 12, 22),
                meal_type="lunch",
                planned_count=10,
                actual_count=9,
                active_members=12,
            ),
        ],
    )
    result = make_forecast(payload)
    assert result["predicted_count"] == 9
    assert result["range_low"] <= result["predicted_count"] <= result["range_high"]
    assert result["decision_support_only"] is True


def test_health():
    response = client.get("/health")
    assert response.status_code == 200
    assert response.json()["ok"] is True


def test_receipt_parser_extracts_shop_date_items_and_total():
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
    result = parse_receipt_text("মুদির দোকান\nতারিখ: 16/12/2026\nচাল 2 কেজি ৫৫০.০০\nসর্বমোট ৫৫০.০০")
    assert result["total_amount"] == 550.0
    assert result["purchase_date"] == "2026-12-16"


def test_receipt_scan_rejects_invalid_base64():
    response = client.post(
        "/scan-receipt",
        json={"image_base64": "not-valid-base64-data" * 4, "mime_type": "image/jpeg"},
    )
    assert response.status_code == 422
