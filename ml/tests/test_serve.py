"""Checks the vision service end to end with the real ONNX model.

Run from ml/:  .venv/bin/python -m pytest -q tests
Uses held-out test photos from data/processed/test when present (after prepare_data.py),
and synthetic images for the quality checks.
"""
import io
import json
import random
from pathlib import Path

import numpy as np
from fastapi.testclient import TestClient
from PIL import Image

from serve.app import META, app

ML = Path(__file__).resolve().parent.parent
client = TestClient(app)


def jpeg(img: Image.Image) -> bytes:
    buf = io.BytesIO()
    img.save(buf, "JPEG", quality=90)
    return buf.getvalue()


def post(*images: bytes):
    return client.post("/predict", files=[("photos", (f"p{i}.jpg", b, "image/jpeg")) for i, b in enumerate(images)])


def test_health_names_the_model_and_its_classes():
    body = client.get("/health").json()
    assert body["ok"] and body["model"] == META["name"]
    assert set(body["classes"]) == {c["id"] for c in META["classes"]}


def test_real_test_photos_are_mostly_classified_correctly():
    test_dir = ML / "data" / "processed" / "test"
    if not test_dir.exists():
        import pytest
        pytest.skip("run prepare_data.py first")
    rng = random.Random(0)
    samples = [(d.name, f) for d in sorted(test_dir.iterdir()) for f in rng.sample(sorted(d.glob("*.jpg")), 5)]
    right = 0
    for label, path in samples:
        body = post(path.read_bytes()).json()
        assert len(body["predictions"]) == 3
        assert abs(sum(p["confidence"] for p in body["predictions"]) - 1) < 0.35
        assert body["model_version"] == META["name"]
        right += body["label"] == label
    # Loose bound: the evaluation report has the exact numbers.
    assert right / len(samples) >= 0.5


def test_a_grey_non_leaf_photo_is_unsure():
    body = post(jpeg(Image.new("RGB", (400, 400), (128, 128, 128)))).json()
    assert body["unsure"] is True
    assert "not_a_leaf" in body["quality"][0]["flags"]


def test_dark_and_tiny_photos_are_flagged():
    flags = post(jpeg(Image.new("RGB", (100, 100), (5, 20, 5)))).json()["quality"][0]["flags"]
    assert "too_dark" in flags and "too_small" in flags


def test_unreadable_files_and_bad_counts_are_handled():
    body = post(b"not an image").json()
    assert body["unsure"] is True and body["quality"][0]["flags"] == ["unreadable"]
    assert client.post("/predict", files=[]).status_code == 422
    noise = jpeg(Image.fromarray(np.random.default_rng(0).integers(0, 255, (300, 300, 3), dtype=np.uint8)))
    assert post(*[noise] * 7).status_code == 422


def test_decompression_bombs_are_refused_without_decoding():
    # 9000 x 9000 = 81 MP, over the 40 MP limit, yet a tiny file.
    buf = io.BytesIO()
    Image.new("L", (9000, 9000)).save(buf, "PNG", optimize=True)
    assert len(buf.getvalue()) < MAX_BYTES_FOR_TEST
    body = post(buf.getvalue()).json()
    assert body["unsure"] is True and body["quality"][0]["flags"] == ["too_large"]


def test_huge_but_allowed_photos_are_shrunk_and_still_classified():
    big = jpeg(Image.new("RGB", (5000, 4000), (40, 120, 40)))
    body = post(big).json()
    assert body["quality"][0]["flags"] != ["unreadable"]
    assert len(body["predictions"]) == 3


MAX_BYTES_FOR_TEST = 10 * 1024 * 1024
