"""Crop Guard vision service: the trained rice-leaf classifier behind a small HTTP API.

POST /predict   multipart "photos" (1-6 images) -> top-3 classes, calibrated confidence,
                photo quality flags and the model version. Probabilities of all usable
                photos are averaged. "unsure" is true when the calibrated confidence is
                under the model's threshold or no photo looks like a usable leaf photo;
                the backend then labels the scan "unsure, sent to officer".
GET  /health    model name, version and classes.

Runs on CPU with onnxruntime. Set VISION_TOKEN to require "Authorization: Bearer <token>".
"""
import io
import json
import os
import warnings
from pathlib import Path

import numpy as np
import onnxruntime as ort
from fastapi import FastAPI, File, Header, HTTPException, UploadFile
from PIL import Image, ImageOps, UnidentifiedImageError

MODEL = Path(os.environ.get("MODEL_PATH", Path(__file__).resolve().parent.parent / "models" / "cropguard-v1"))
META = json.loads(MODEL.with_suffix(".json").read_text())
SESSION = ort.InferenceSession(str(MODEL.with_suffix(".onnx")), providers=["CPUExecutionProvider"])
TOKEN = os.environ.get("VISION_TOKEN", "")
MAX_PHOTOS, MAX_BYTES = 6, 10 * 1024 * 1024
# A small file can still decode to gigabytes (a "decompression bomb"): refuse anything over
# 40 MP, and shrink big photos while decoding, since the model only needs a few hundred pixels.
Image.MAX_IMAGE_PIXELS = 40_000_000
warnings.simplefilter("error", Image.DecompressionBombWarning)
DECODE_SIDE = 1024

INPUT = META["input"]
MEAN = np.array(INPUT["mean"], dtype=np.float32).reshape(3, 1, 1)
STD = np.array(INPUT["std"], dtype=np.float32).reshape(3, 1, 1)
CLASSES = META["classes"]

app = FastAPI(title="AgriNest Crop Guard", version=META["version"])


def decode(raw: bytes) -> Image.Image:
    img = Image.open(io.BytesIO(raw))
    img.draft("RGB", (DECODE_SIDE, DECODE_SIDE))  # JPEG: decode at a reduced scale, cheaply
    img = ImageOps.exif_transpose(img).convert("RGB")
    img.thumbnail((DECODE_SIDE, DECODE_SIDE))
    return img


def quality(img: Image.Image) -> list[str]:
    """Cheap checks a farmer can act on: retake the photo closer, in light, holding still."""
    flags = []
    if min(img.size) < 128:
        flags.append("too_small")
    small = np.asarray(img.resize((256, 256)), dtype=np.float32)
    gray = small.mean(axis=2)
    brightness = float(gray.mean())
    if brightness < 40:
        flags.append("too_dark")
    elif brightness > 225:
        flags.append("too_bright")
    lap = -4 * gray[1:-1, 1:-1] + gray[:-2, 1:-1] + gray[2:, 1:-1] + gray[1:-1, :-2] + gray[1:-1, 2:]
    if float(lap.var()) < 25:
        flags.append("blurry")
    r, g, b = small[..., 0], small[..., 1], small[..., 2]
    # Leaf tissue: green, yellow or brown, not grey sky, soil-grey or skin-pink.
    plant = ((g > b * 1.05) & (g + r > 2.2 * b)) | ((r > 90) & (g > 70) & (b < 0.75 * g))
    if float(plant.mean()) < 0.15:
        flags.append("not_a_leaf")
    return flags


def tensor(img: Image.Image) -> np.ndarray:
    w, h = img.size
    scale = INPUT["resize"] / min(w, h)
    img = img.resize((max(1, round(w * scale)), max(1, round(h * scale))), Image.Resampling.BILINEAR)
    w, h = img.size
    s = INPUT["size"]
    left, top = (w - s) // 2, (h - s) // 2
    img = img.crop((left, top, left + s, top + s))
    x = np.asarray(img, dtype=np.float32).transpose(2, 0, 1) / 255.0
    return (x - MEAN) / STD


def softmax(z: np.ndarray) -> np.ndarray:
    z = z - z.max(axis=1, keepdims=True)
    e = np.exp(z)
    return e / e.sum(axis=1, keepdims=True)


@app.get("/health")
def health():
    return {"ok": True, "model": META["name"], "version": META["version"], "classes": [c["id"] for c in CLASSES]}


@app.post("/predict")
# A plain def: FastAPI runs it in a worker thread, so decoding and inference never block /health.
def predict(photos: list[UploadFile] = File(...), authorization: str | None = Header(default=None)):
    if TOKEN and authorization != f"Bearer {TOKEN}":
        raise HTTPException(401, "bad token")
    if not 1 <= len(photos) <= MAX_PHOTOS:
        raise HTTPException(422, f"send 1 to {MAX_PHOTOS} photos")

    per_photo, batch = [], []
    for f in photos:
        raw = f.file.read(MAX_BYTES + 1)
        if len(raw) > MAX_BYTES:
            per_photo.append({"flags": ["too_large"]})
            continue
        try:
            img = decode(raw)
        except (Image.DecompressionBombError, Image.DecompressionBombWarning):
            per_photo.append({"flags": ["too_large"]})
            continue
        except (UnidentifiedImageError, OSError, ValueError, SyntaxError):
            per_photo.append({"flags": ["unreadable"]})
            continue
        flags = quality(img)
        per_photo.append({"flags": flags})
        if "unreadable" not in flags:
            batch.append((tensor(img), flags))

    if not batch:
        return {"label": "unknown", "confidence": 0.0, "predictions": [], "unsure": True, "quality": per_photo,
                "model_version": META["name"]}

    # Photos that look like leaves count; if none does, all count and the answer is marked unsure.
    usable = [x for x, flags in batch if "not_a_leaf" not in flags] or [x for x, _ in batch]
    logits = SESSION.run(None, {"image": np.stack(usable)})[0]
    probs = softmax(logits / META["temperature"]).mean(axis=0)
    order = np.argsort(-probs)[:3]
    top = [{"label": CLASSES[i]["id"], "name_en": CLASSES[i]["en"], "name_bn": CLASSES[i]["bn"], "confidence": round(float(probs[i]), 4)} for i in order]
    no_leaf = all("not_a_leaf" in flags for _, flags in batch)
    unsure = top[0]["confidence"] < META["unsure_threshold"] or no_leaf

    return {
        "label": top[0]["label"],
        "confidence": top[0]["confidence"],
        "severity": CLASSES[order[0]]["severity"],
        "predictions": top,
        "unsure": bool(unsure),
        "quality": per_photo,
        "model_version": META["name"],
    }
