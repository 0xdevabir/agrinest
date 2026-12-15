"""Builds the train/val/test image folders for Crop Guard from the raw datasets.

Sources (put them under ml/data/raw/, which git ignores):
  * agml_bd/*.parquet  Project-AgML "rice_disease_classification_bangladesh" (raw config, CC BY 4.0).
  * folders/<name>/<class folder>/*.jpg  any folder-per-class dataset, e.g. RiceLeafBD or
    Dhan-Shomadhan downloaded from Mendeley Data in a browser. Class folder names are matched
    to taxonomy.json "folder" names, case-insensitively.

Photos are resized (short side 320 px) and re-saved as JPEG, which also drops EXIF.
Near-duplicate photos (same 64-bit difference hash) always land in the same split, so the
test set never contains a resized copy of a training photo. Splits are stratified by class.

Usage: python prepare_data.py [--seed 42]
"""
import argparse
import collections
import hashlib
import io
import json
import random
import shutil
from pathlib import Path

from PIL import Image, ImageOps

ROOT = Path(__file__).resolve().parent
RAW = ROOT / "data" / "raw"
OUT = ROOT / "data" / "processed"
SHORT_SIDE = 320
SPLITS = (("train", 0.70), ("val", 0.15), ("test", 0.15))


def load_taxonomy():
    tax = json.loads((ROOT / "taxonomy.json").read_text())
    by_source = collections.defaultdict(dict)
    for c in tax["classes"]:
        for source, names in c["sources"].items():
            for n in names:
                by_source[source][n.lower()] = c["id"]
    return tax, by_source


def dhash(img: Image.Image) -> str:
    g = img.convert("L").resize((9, 8), Image.Resampling.BILINEAR)
    px = list(g.getdata())
    bits = "".join("1" if px[r * 9 + c] > px[r * 9 + c + 1] else "0" for r in range(8) for c in range(8))
    return f"{int(bits, 2):016x}"


def normalise(raw: bytes) -> tuple[bytes, str] | None:
    try:
        img = Image.open(io.BytesIO(raw))
        img = ImageOps.exif_transpose(img).convert("RGB")
    except Exception:
        return None
    w, h = img.size
    scale = SHORT_SIDE / min(w, h)
    if scale < 1:
        img = img.resize((max(1, round(w * scale)), max(1, round(h * scale))), Image.Resampling.LANCZOS)
    buf = io.BytesIO()
    img.save(buf, "JPEG", quality=90)
    return buf.getvalue(), dhash(img)


def from_agml(mapping):
    import pyarrow.parquet as pq

    names = None
    for f in sorted((RAW / "agml_bd").glob("*.parquet")):
        table = pq.read_table(f)
        if names is None:
            meta = json.loads(table.schema.metadata[b"huggingface"])
            names = meta["info"]["features"]["label"]["names"]
        for row in table.to_pylist():
            source_label = names[row["label"]]
            cls = mapping.get(source_label.lower())
            if cls:
                yield "agml_bd", cls, row["image"]["bytes"]


def from_folders(mapping):
    base = RAW / "folders"
    if not base.exists():
        return
    for dataset in sorted(p for p in base.iterdir() if p.is_dir()):
        for class_dir in sorted(p for p in dataset.rglob("*") if p.is_dir()):
            cls = mapping.get(class_dir.name.lower().replace("_", " ")) or mapping.get(class_dir.name.lower())
            if not cls:
                continue
            for img in sorted(class_dir.iterdir()):
                if img.suffix.lower() in {".jpg", ".jpeg", ".png", ".webp"}:
                    yield dataset.name, cls, img.read_bytes()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--seed", type=int, default=42)
    args = ap.parse_args()

    tax, by_source = load_taxonomy()
    groups = collections.defaultdict(list)  # (class, dhash) -> [(source, jpeg bytes)]
    seen_md5 = set()
    skipped = collections.Counter()
    for source, cls, raw in [*from_agml(by_source["agml_bd"]), *from_folders(by_source["folder"])]:
        md5 = hashlib.md5(raw).hexdigest()
        if md5 in seen_md5:
            skipped["exact duplicate"] += 1
            continue
        seen_md5.add(md5)
        out = normalise(raw)
        if not out:
            skipped["unreadable"] += 1
            continue
        jpeg, h = out
        groups[(cls, h)].append((source, jpeg))

    rng = random.Random(args.seed)
    by_class = collections.defaultdict(list)
    for (cls, h), items in groups.items():
        by_class[cls].append(items)

    if OUT.exists():
        shutil.rmtree(OUT)
    counts = {s: collections.Counter() for s, _ in SPLITS}
    sources = collections.Counter()
    for cls, class_groups in sorted(by_class.items()):
        rng.shuffle(class_groups)
        n = sum(len(g) for g in class_groups)
        bounds, acc = [], 0.0
        for _, frac in SPLITS:
            acc += frac
            bounds.append(acc * n)
        placed = 0
        for g in class_groups:
            split = next(s for (s, _), b in zip(SPLITS, bounds) if placed < b)
            for i, (source, jpeg) in enumerate(g):
                d = OUT / split / cls
                d.mkdir(parents=True, exist_ok=True)
                (d / f"{source}_{hashlib.md5(jpeg).hexdigest()[:12]}_{i}.jpg").write_bytes(jpeg)
                counts[split][cls] += 1
                sources[source] += 1
            placed += len(g)

    near_dups = sum(len(g) - 1 for g in groups.values())
    manifest = {
        "seed": args.seed,
        "classes": [c["id"] for c in tax["classes"]],
        "splits": {s: dict(sorted(c.items())) for s, c in counts.items()},
        "sources": dict(sources),
        "near_duplicates_kept_together": near_dups,
        "skipped": dict(skipped),
    }
    (OUT / "manifest.json").write_text(json.dumps(manifest, indent=2))
    print(json.dumps(manifest, indent=2))


if __name__ == "__main__":
    main()
