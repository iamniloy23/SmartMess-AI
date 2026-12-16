from __future__ import annotations

import base64
import binascii
import io
import re
import hmac
import os
from datetime import date, datetime
from typing import Literal

import numpy as np
import pytesseract
from fastapi import FastAPI, Header, HTTPException
from PIL import Image, ImageEnhance, ImageOps
from pydantic import BaseModel, Field
from pytesseract import Output
from pytesseract.pytesseract import TesseractNotFoundError
from sklearn.ensemble import RandomForestRegressor

MealType = Literal["breakfast", "lunch", "dinner"]
ReceiptMimeType = Literal["image/jpeg", "image/png", "image/webp"]
MAX_RECEIPT_BYTES = 5 * 1024 * 1024
MAX_RECEIPT_PIXELS = 18_000_000

app = FastAPI(title="SmartMess AI Forecast and Receipt Service", version="1.1.0")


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


class ReceiptScanRequest(BaseModel):
    image_base64: str = Field(min_length=32, max_length=7_000_000)
    mime_type: ReceiptMimeType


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


def _normalize_receipt_digits(text: str) -> str:
    bengali = "০১২৩৪৫৬৭৮৯"
    arabic = "٠١٢٣٤٥٦٧٨٩"
    translation = {ord(char): str(index) for index, char in enumerate(bengali)}
    translation.update({ord(char): str(index) for index, char in enumerate(arabic)})
    return text.translate(translation)


def _amounts_in_line(line: str) -> list[float]:
    normalized = _normalize_receipt_digits(line).replace("৳", " ")
    matches = re.findall(r"(?<![\d])(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?(?!\d)", normalized)
    amounts: list[float] = []
    for match in matches:
        try:
            value = float(match.replace(",", ""))
        except ValueError:
            continue
        if 0 < value <= 100_000_000:
            amounts.append(round(value, 2))
    return amounts


def parse_receipt_text(raw_text: str) -> dict:
    """Extract editable receipt fields from OCR text; all values require manager review."""
    normalized_text = _normalize_receipt_digits(raw_text or "")
    lines = [re.sub(r"\s+", " ", line).strip() for line in normalized_text.splitlines()]
    lines = [line for line in lines if line]

    merchant = None
    merchant_skip = ("receipt", "invoice", "cash memo", "tax invoice", "date:", "time:", "phone:", "mobile:")
    for line in lines[:8]:
        lowered = line.lower()
        if any(term in lowered for term in merchant_skip):
            continue
        if not re.search(r"\d{5,}", line) and len(line) >= 2:
            merchant = line[:180]
            break

    purchase_date = None
    date_patterns = [
        (r"\b(20\d{2})[./-](\d{1,2})[./-](\d{1,2})\b", "ymd"),
        (r"\b(\d{1,2})[./-](\d{1,2})[./-](20\d{2}|\d{2})\b", "dmy"),
    ]
    for line in lines:
        for pattern, order in date_patterns:
            match = re.search(pattern, line)
            if not match:
                continue
            try:
                if order == "ymd":
                    year, month, day = map(int, match.groups())
                else:
                    day, month, year = map(int, match.groups())
                    if year < 100:
                        year += 2000
                purchase_date = date(year, month, day).isoformat()
                break
            except ValueError:
                continue
        if purchase_date:
            break

    total_keywords = (
        "grand total", "net payable", "amount due", "total payable",
        "total amount", "net total", "payable", "total", "সর্বমোট", "মোট"
    )
    excluded_item_keywords = (
        "subtotal", "sub total", "grand total", "net payable",
        "amount due", "total payable", "total amount", "net total",
        "payable", "total", "vat", "tax", "discount", "change",
        "cash", "paid", "due", "সর্বমোট", "মোট", "ভ্যাট", "ছাড়"
    )

    total_candidates: list[tuple[int, int, float]] = []
    for index, line in enumerate(lines):
        lowered = line.lower()
        amount_values = _amounts_in_line(line)
        if not amount_values:
            continue
        if any(keyword in lowered for keyword in total_keywords) and "subtotal" not in lowered and "sub total" not in lowered:
            priority = 4 if any(word in lowered for word in ("grand total", "net payable", "total payable", "amount due", "সর্বমোট")) else 3
            total_candidates.append((priority, index, amount_values[-1]))

    total_amount = None
    if total_candidates:
        total_amount = max(total_candidates, key=lambda item: (item[0], item[1]))[2]
    else:
        # Receipts sometimes print the TOTAL label on one line and its amount on the next.
        for index, line in enumerate(lines[:-1]):
            lowered = line.lower()
            if any(keyword in lowered for keyword in ("total", "payable", "মোট", "সর্বমোট")):
                next_amounts = _amounts_in_line(lines[index + 1])
                if next_amounts:
                    total_amount = next_amounts[-1]
        if total_amount is None:
            numeric_lines = [(index, _amounts_in_line(line)[-1]) for index, line in enumerate(lines) if _amounts_in_line(line)]
            if numeric_lines:
                total_amount = numeric_lines[-1][1]

    items: list[dict] = []
    for line in lines:
        lowered = line.lower()
        if any(keyword in lowered for keyword in excluded_item_keywords):
            continue
        amount_values = _amounts_in_line(line)
        if not amount_values:
            continue
        amount = amount_values[-1]
        # Item rows generally end with a price; skip lines that appear to be dates or phone numbers.
        if re.search(r"\b(?:20\d{2}|01[3-9]\d{8})\b", line):
            continue
        name = re.sub(r"[\s:;|=\-]+$", "", re.sub(r"(?:৳\s*)?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d{1,2})?\s*$", "", line)).strip()
        if len(name) < 2 or len(name) > 140 or len(items) >= 40:
            continue
        items.append({"name": name, "amount": amount})

    return {
        "merchant": merchant,
        "purchase_date": purchase_date,
        "total_amount": total_amount,
        "items": items,
        "raw_text": normalized_text[:20_000],
    }


def scan_receipt_image(image_bytes: bytes) -> dict:
    try:
        with Image.open(io.BytesIO(image_bytes)) as source:
            if source.format not in {"JPEG", "PNG", "WEBP"}:
                raise HTTPException(status_code=415, detail="Use a JPG, PNG or WEBP receipt image.")
            if source.width * source.height > MAX_RECEIPT_PIXELS:
                raise HTTPException(status_code=413, detail="Receipt image dimensions are too large.")
            image = ImageOps.exif_transpose(source).convert("RGB")
    except HTTPException:
        raise
    except Exception as exc:
        raise HTTPException(status_code=422, detail="The uploaded file is not a readable image.") from exc

    image.thumbnail((2600, 4200))
    image = ImageOps.grayscale(image)
    image = ImageEnhance.Contrast(image).enhance(1.45)
    if image.width < 1300:
        scale = min(2.0, 1300 / max(image.width, 1))
        image = image.resize((int(image.width * scale), int(image.height * scale)))

    try:
        raw_text = pytesseract.image_to_string(image, lang="eng+ben", config="--oem 1 --psm 6")
        details = pytesseract.image_to_data(image, lang="eng+ben", config="--oem 1 --psm 6", output_type=Output.DICT)
    except TesseractNotFoundError as exc:
        raise HTTPException(status_code=503, detail="Receipt OCR is not installed on the AI service yet.") from exc
    except pytesseract.TesseractError as exc:
        raise HTTPException(status_code=503, detail="Receipt OCR could not read this image. Try a clearer photo.") from exc

    confidence_values = []
    for value in details.get("conf", []):
        try:
            confidence = float(value)
            if confidence >= 0:
                confidence_values.append(confidence)
        except (TypeError, ValueError):
            continue
    confidence = round(sum(confidence_values) / len(confidence_values), 1) if confidence_values else 0.0

    parsed = parse_receipt_text(raw_text)
    return {
        **parsed,
        "confidence": confidence,
        "needs_review": confidence < 55 or parsed["total_amount"] is None,
        "language": "English and Bengali OCR",
    }


@app.get("/health")
def health() -> dict:
    return {"ok": True, "service": "smartmess-forecast-and-receipt-ocr"}


@app.post("/predict")
def predict(payload: ForecastRequest) -> dict:
    return make_forecast(payload)


@app.post("/scan-receipt")
def scan_receipt(
    payload: ReceiptScanRequest,
    authorization: str | None = Header(default=None),
) -> dict:
    expected_token = os.getenv("AI_SERVICE_TOKEN", "").strip()
    if not expected_token:
        raise HTTPException(status_code=503, detail="Receipt scanning is not configured on the AI service.")
    scheme, _, supplied_token = (authorization or "").partition(" ")
    if scheme.lower() != "bearer" or not hmac.compare_digest(supplied_token, expected_token):
        raise HTTPException(status_code=403, detail="Receipt scanner access is not authorized.")
    try:
        image_bytes = base64.b64decode(payload.image_base64, validate=True)
    except (binascii.Error, ValueError) as exc:
        raise HTTPException(status_code=422, detail="Receipt image data is invalid.") from exc
    if not image_bytes or len(image_bytes) > MAX_RECEIPT_BYTES:
        raise HTTPException(status_code=413, detail="Receipt image must be smaller than 5 MB.")
    return scan_receipt_image(image_bytes)
