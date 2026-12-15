"""Trains the Crop Guard rice-leaf classifier and exports it to ONNX.

Model: MobileNetV3-Large (ImageNet weights), fine-tuned on Bangladeshi field photos from
ml/data/processed (see prepare_data.py). Class-weighted loss with label smoothing; the
backbone is frozen for the first epochs, then everything trains with a cosine schedule.
The checkpoint with the best validation macro-F1 is kept.

After training:
  * temperature scaling on the validation set, so the confidence means what it says;
  * an "unsure" threshold on the calibrated top probability, chosen on validation so that
    about 95 % of correct predictions pass. Below it the API says "unsure, sent to officer";
  * a held-out test report: macro-F1, per-class precision/recall, confusion matrix,
    calibration (ECE) and accuracy/coverage at the threshold;
  * ONNX export, checked against PyTorch on real test images.

Usage: python train.py [--epochs 18] [--version v1]
"""
import argparse
import json
import math
import time
from pathlib import Path

import numpy as np
import torch
import torch.nn as nn
from sklearn.metrics import classification_report, confusion_matrix, f1_score
from torch.utils.data import DataLoader
from torchvision import datasets, models, transforms

ROOT = Path(__file__).resolve().parent
DATA = ROOT / "data" / "processed"
MODELS = ROOT / "models"
REPORTS = ROOT / "reports"
MEAN, STD, SIZE = [0.485, 0.456, 0.406], [0.229, 0.224, 0.225], 224


def loaders(batch: int):
    train_tf = transforms.Compose([
        transforms.RandomResizedCrop(SIZE, scale=(0.55, 1.0)),
        transforms.RandomHorizontalFlip(),
        transforms.RandomVerticalFlip(),
        transforms.RandomRotation(20),
        transforms.ColorJitter(0.3, 0.3, 0.3, 0.04),
        transforms.ToTensor(),
        transforms.Normalize(MEAN, STD),
    ])
    eval_tf = transforms.Compose([transforms.Resize(256), transforms.CenterCrop(SIZE), transforms.ToTensor(), transforms.Normalize(MEAN, STD)])
    sets = {
        "train": datasets.ImageFolder(DATA / "train", train_tf),
        "val": datasets.ImageFolder(DATA / "val", eval_tf),
        "test": datasets.ImageFolder(DATA / "test", eval_tf),
    }
    assert sets["train"].classes == sets["val"].classes == sets["test"].classes
    dl = {k: DataLoader(v, batch_size=batch, shuffle=(k == "train"), num_workers=2, persistent_workers=True) for k, v in sets.items()}
    return sets, dl


@torch.no_grad()
def logits_of(model, loader, device):
    model.eval()
    out, ys = [], []
    for x, y in loader:
        out.append(model(x.to(device)).float().cpu())
        ys.append(y)
    return torch.cat(out), torch.cat(ys)


def fit_temperature(logits, labels) -> float:
    t = torch.ones(1, requires_grad=True)
    opt = torch.optim.LBFGS([t], lr=0.05, max_iter=200)
    nll = nn.CrossEntropyLoss()

    def step():
        opt.zero_grad()
        loss = nll(logits / t.clamp(min=0.05), labels)
        loss.backward()
        return loss

    opt.step(step)
    return float(t.clamp(min=0.05).item())


def ece(probs: np.ndarray, labels: np.ndarray, bins: int = 10):
    conf, pred = probs.max(1), probs.argmax(1)
    edges = np.linspace(0, 1, bins + 1)
    total, rows = 0.0, []
    for lo, hi in zip(edges[:-1], edges[1:]):
        m = (conf > lo) & (conf <= hi)
        if m.any():
            acc, c = float((pred[m] == labels[m]).mean()), float(conf[m].mean())
            total += m.mean() * abs(acc - c)
            rows.append({"from": round(float(lo), 1), "to": round(float(hi), 1), "n": int(m.sum()), "accuracy": round(acc, 4), "confidence": round(c, 4)})
    return float(total), rows


def plots(cm, classes, rel_rows, path_cm, path_rel):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt

    fig, ax = plt.subplots(figsize=(7.5, 6.5))
    norm = cm / cm.sum(1, keepdims=True).clip(min=1)
    ax.imshow(norm, cmap="Greens", vmin=0, vmax=1)
    ax.set_xticks(range(len(classes)), classes, rotation=45, ha="right")
    ax.set_yticks(range(len(classes)), classes)
    for i in range(len(classes)):
        for j in range(len(classes)):
            ax.text(j, i, cm[i, j], ha="center", va="center", color="white" if norm[i, j] > 0.6 else "black", fontsize=9)
    ax.set_xlabel("Predicted")
    ax.set_ylabel("True")
    ax.set_title("Crop Guard: held-out test confusion matrix")
    fig.tight_layout()
    fig.savefig(path_cm, dpi=130)
    plt.close(fig)

    fig, ax = plt.subplots(figsize=(5, 5))
    ax.plot([0, 1], [0, 1], "--", color="grey", label="perfect calibration")
    ax.plot([r["confidence"] for r in rel_rows], [r["accuracy"] for r in rel_rows], "o-", color="#2f7d32", label="model (after temperature scaling)")
    ax.set_xlabel("Confidence")
    ax.set_ylabel("Accuracy")
    ax.set_title("Reliability on the held-out test set")
    ax.legend()
    fig.tight_layout()
    fig.savefig(path_rel, dpi=130)
    plt.close(fig)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--epochs", type=int, default=18)
    ap.add_argument("--freeze-epochs", type=int, default=2)
    ap.add_argument("--batch", type=int, default=32)
    ap.add_argument("--lr", type=float, default=1e-3)
    ap.add_argument("--version", default="v1")
    ap.add_argument("--seed", type=int, default=42)
    args = ap.parse_args()

    torch.manual_seed(args.seed)
    np.random.seed(args.seed)
    device = torch.device("mps" if torch.backends.mps.is_available() else "cuda" if torch.cuda.is_available() else "cpu")
    sets, dl = loaders(args.batch)
    classes = sets["train"].classes
    print(f"device={device} classes={classes} sizes={ {k: len(v) for k, v in sets.items()} }", flush=True)

    model = models.mobilenet_v3_large(weights=models.MobileNet_V3_Large_Weights.IMAGENET1K_V2)
    model.classifier[3] = nn.Linear(model.classifier[3].in_features, len(classes))
    model.to(device)

    counts = np.bincount([y for _, y in sets["train"].samples], minlength=len(classes))
    weights = torch.tensor(counts.sum() / (len(classes) * counts), dtype=torch.float32, device=device)
    loss_fn = nn.CrossEntropyLoss(weight=weights, label_smoothing=0.1)

    opt = torch.optim.AdamW(model.parameters(), lr=args.lr, weight_decay=1e-4)
    steps = args.epochs * len(dl["train"])
    sched = torch.optim.lr_scheduler.LambdaLR(opt, lambda s: 0.5 * (1 + math.cos(math.pi * min(1.0, s / steps))))

    best_f1, best_state, history = -1.0, None, []
    for epoch in range(1, args.epochs + 1):
        frozen = epoch <= args.freeze_epochs
        for p in model.features.parameters():
            p.requires_grad = not frozen
        model.train()
        t0, total, n = time.time(), 0.0, 0
        for x, y in dl["train"]:
            x, y = x.to(device), y.to(device)
            opt.zero_grad()
            loss = loss_fn(model(x), y)
            loss.backward()
            opt.step()
            sched.step()
            total += loss.item() * len(y)
            n += len(y)
        vl, vy = logits_of(model, dl["val"], device)
        vf1 = f1_score(vy.numpy(), vl.argmax(1).numpy(), average="macro")
        vacc = float((vl.argmax(1) == vy).float().mean())
        history.append({"epoch": epoch, "train_loss": round(total / n, 4), "val_macro_f1": round(vf1, 4), "val_accuracy": round(vacc, 4), "seconds": round(time.time() - t0, 1)})
        print(json.dumps(history[-1]), flush=True)
        if vf1 > best_f1:
            best_f1, best_state = vf1, {k: v.detach().cpu().clone() for k, v in model.state_dict().items()}

    model.load_state_dict(best_state)
    model.to(device)

    # Calibration and the "unsure" threshold come from validation only.
    vl, vy = logits_of(model, dl["val"], device)
    temperature = fit_temperature(vl, vy)
    vp = torch.softmax(vl / temperature, 1).numpy()
    correct_conf = vp.max(1)[vp.argmax(1) == vy.numpy()]
    threshold = float(np.quantile(correct_conf, 0.05)) if len(correct_conf) else 0.5

    # Held-out test report.
    tl, ty = logits_of(model, dl["test"], device)
    tp = torch.softmax(tl / temperature, 1).numpy()
    y, pred = ty.numpy(), tp.argmax(1)
    report = classification_report(y, pred, target_names=classes, output_dict=True, zero_division=0)
    cm = confusion_matrix(y, pred, labels=list(range(len(classes))))
    ece_after, rel_rows = ece(tp, y)
    ece_before, _ = ece(torch.softmax(tl, 1).numpy(), y)
    sure = tp.max(1) >= threshold
    top3 = float(np.mean([y[i] in np.argsort(-tp[i])[:3] for i in range(len(y))]))

    MODELS.mkdir(exist_ok=True)
    REPORTS.mkdir(exist_ok=True)
    name = f"cropguard-{args.version}"
    onnx_path = MODELS / f"{name}.onnx"

    model.eval().cpu()
    dummy = torch.randn(1, 3, SIZE, SIZE)
    torch.onnx.export(model, dummy, onnx_path, input_names=["image"], output_names=["logits"],
                      dynamic_axes={"image": {0: "batch"}, "logits": {0: "batch"}}, opset_version=17, dynamo=False)

    import onnxruntime as ort
    sess = ort.InferenceSession(str(onnx_path), providers=["CPUExecutionProvider"])
    xb, _ = next(iter(DataLoader(sets["test"], batch_size=16)))
    with torch.no_grad():
        ref = model(xb).numpy()
    got = sess.run(None, {"image": xb.numpy()})[0]
    max_diff = float(np.abs(ref - got).max())
    assert max_diff < 1e-3, f"ONNX output differs from PyTorch by {max_diff}"

    taxonomy = {c["id"]: c for c in json.loads((ROOT / "taxonomy.json").read_text())["classes"]}
    metrics = {
        "test_images": int(len(y)),
        "macro_f1": round(float(f1_score(y, pred, average="macro")), 4),
        "accuracy": round(float((pred == y).mean()), 4),
        "top3_accuracy": round(top3, 4),
        "ece_before_calibration": round(ece_before, 4),
        "ece_after_calibration": round(ece_after, 4),
        "unsure_threshold": round(threshold, 4),
        "coverage_at_threshold": round(float(sure.mean()), 4),
        "accuracy_when_sure": round(float((pred[sure] == y[sure]).mean()) if sure.any() else 0.0, 4),
        "per_class": {c: {k: round(v, 4) for k, v in report[c].items()} for c in classes},
        "onnx_max_abs_diff": max_diff,
    }
    meta = {
        "name": name,
        "version": args.version,
        "architecture": "mobilenet_v3_large (ImageNet-1k V2 weights, fine-tuned)",
        "input": {"size": SIZE, "resize": 256, "mean": MEAN, "std": STD, "layout": "NCHW", "color": "RGB"},
        "classes": [{"id": c, "en": taxonomy[c]["en"], "bn": taxonomy[c]["bn"], "severity": taxonomy[c]["severity"]} for c in classes],
        "temperature": round(temperature, 4),
        "unsure_threshold": round(threshold, 4),
        "metrics": metrics,
        "training": {"epochs": args.epochs, "freeze_epochs": args.freeze_epochs, "batch": args.batch, "lr": args.lr, "seed": args.seed,
                     "best_val_macro_f1": round(best_f1, 4), "history": history, "device": str(device),
                     "data": json.loads((DATA / "manifest.json").read_text())},
        "trained_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
    }
    (MODELS / f"{name}.json").write_text(json.dumps(meta, indent=2, ensure_ascii=False))
    (REPORTS / f"{name}-eval.json").write_text(json.dumps({"metrics": metrics, "confusion_matrix": {"labels": classes, "rows": cm.tolist()}, "reliability": rel_rows}, indent=2))
    plots(cm, classes, rel_rows, REPORTS / f"{name}-confusion.png", REPORTS / f"{name}-reliability.png")
    print(json.dumps(metrics, indent=2), flush=True)


if __name__ == "__main__":
    main()
