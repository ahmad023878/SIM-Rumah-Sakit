#!/usr/bin/env python3
"""M3 batch inference helper for M5 Hybrid DSS."""
import json
import sys
import warnings
from pathlib import Path

import joblib
import pandas as pd

warnings.filterwarnings("ignore", category=UserWarning)
warnings.filterwarnings("ignore", category=FutureWarning)

BASE = Path(__file__).resolve().parent
OUT = BASE / "output"
model_path = OUT / "m3_adaboost_model.joblib"
meta_path = OUT / "m3_model_artifact.json"
metrics_path = OUT / "m3_model_metrics.json"
COLS = [
    "poli", "doctor_id", "source", "registration_hour", "weekday",
    "month", "queue_ahead_count", "slot_duration_minutes"
]


def load_metadata():
    if not meta_path.is_file():
        raise RuntimeError("File metadata model M3 tidak ditemukan: output/m3_model_artifact.json")
    raw = json.loads(meta_path.read_text(encoding="utf-8"))

    # A valid artifact is a JSON object. Some local installations may have
    # accidentally saved a JSON array; recover only from a verified trained
    # metrics object, never infer that the model is ready from an array.
    if isinstance(raw, list):
        raw = next((item for item in raw if isinstance(item, dict) and item.get("status") == "ready"), None)
    if not isinstance(raw, dict) or raw.get("status") != "ready":
        metrics = {}
        if metrics_path.is_file():
            candidate = json.loads(metrics_path.read_text(encoding="utf-8"))
            if isinstance(candidate, dict):
                metrics = candidate
        if metrics.get("status") == "trained" and model_path.is_file():
            raw = {
                "status": "ready",
                "model_name": "AdaBoost Regression",
                "sample_count": metrics.get("sample_count"),
                "features": metrics.get("features", COLS),
                "metadata_recovered_from": "m3_model_metrics.json"
            }
        else:
            raise RuntimeError(
                "Metadata model M3 tidak valid atau belum ready. "
                "Periksa output/m3_model_artifact.json dan jalankan ulang training M3 jika diperlukan."
            )
    return raw


def main():
    meta = load_metadata()
    if not model_path.is_file():
        raise RuntimeError("File model AdaBoost M3 tidak ditemukan: output/m3_adaboost_model.joblib")

    payload = json.load(sys.stdin)
    is_batch = isinstance(payload, list)
    rows = payload if is_batch else [payload]
    if not rows:
        print(json.dumps({"status": "ok", "predictions": [], "model_name": meta.get("model_name"), "sample_count": meta.get("sample_count")}))
        return 0
    if not all(isinstance(row, dict) for row in rows):
        raise ValueError("Format input batch M3 tidak valid: setiap kandidat harus berupa objek fitur JSON.")

    frame = pd.DataFrame([{key: row.get(key) for key in COLS} for row in rows], columns=COLS)
    model = joblib.load(model_path)  # exactly one model load per batch
    values = model.predict(frame)
    predictions = [round(max(1.0, min(240.0, float(value))), 3) for value in values]

    result = {
        "status": "ok",
        "predictions": predictions,
        "model_name": meta.get("model_name", "AdaBoost Regression"),
        "sample_count": meta.get("sample_count")
    }
    if not is_batch:
        result["predicted_minutes"] = predictions[0]
    print(json.dumps(result))
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception as exc:
        print(json.dumps({"status": "error", "message": str(exc)}, ensure_ascii=False))
        raise SystemExit(2)
