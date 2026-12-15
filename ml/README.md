# Crop Guard model (`cropguard-v1`)

AgriNest's own rice-leaf classifier. It gives the first look at a farmer's photo, and the officer gives the verdict. If the model is unsure, it says so and sends the scan to the officer.

## Results on held-out test photos

The test set has 403 photos the model never saw in training. Near-duplicate photos are always kept in the same split.

| Metric | Value |
|---|---|
| Macro-F1 | **0.756** |
| Accuracy | 79.4 % |
| Top-3 accuracy (right answer among the 3 shown) | 95.8 % |
| Calibration error (ECE), before → after temperature scaling | 0.105 → 0.064 |
| "Unsure" threshold (calibrated confidence) | 0.443 |
| Share of photos answered with confidence | 91.6 % |
| Accuracy on those photos | 83.2 % |

| Class | Precision | Recall | F1 | Test photos |
|---|---|---|---|---|
| healthy | 0.82 | 0.93 | 0.87 | 89 |
| rice_blast | 0.89 | 0.86 | 0.87 | 100 |
| insect_damage | 0.89 | 0.76 | 0.82 | 42 |
| leaf_scald | 0.78 | 0.79 | 0.78 | 62 |
| tungro | 0.70 | 0.74 | 0.72 | 35 |
| leaffolder | 0.68 | 0.69 | 0.68 | 36 |
| rice_stripe | 0.59 | 0.49 | 0.54 | 39 |

Plots and raw numbers:

- `reports/cropguard-v1-confusion.png`
- `reports/cropguard-v1-reliability.png`
- `reports/cropguard-v1-eval.json`

### Known weaknesses

- **Blast called healthy.** 8 of the 100 blast test photos were predicted *healthy*. That is the most harmful mistake, and the officer review is the safety net for it.
- **Rice stripe is the weakest class.** It is often confused with leaf scald.
- **Test set comes from the same dataset.** The test photos come from the same collection as the training photos, so this is not yet an evaluation on fully independent field photos.
  - Photos from our own pilot, labelled by officers, become that independent test set.
  - `php artisan agrinest:export-labels` exports them for this purpose.
- **Rice only.** Other crops still use Nova's vision model, then the colour check.

## Data

**Project-AgML "rice_disease_classification_bangladesh"** (raw config, CC BY 4.0, https://huggingface.co/datasets/Project-AgML/rice_disease_classification_bangladesh):

- 2,769 field photos from Bangladesh.
- After removing 36 exact duplicates and the 16-photo "Rice" class, 2,717 photos remain.
- They are split 70 / 15 / 15 into train, validation and test, stratified by class.

**Bangladeshi Mendeley datasets.** RiceLeafBD (https://data.mendeley.com/datasets/kx9rx8p2mz) and Dhan-Shomadhan (DIU, https://data.mendeley.com/datasets/znsxdctwtt) are CC BY 4.0, but Mendeley blocks automated downloads. To add them:

1. Download them in a browser.
2. Unpack each one into `data/raw/folders/<name>/`.
3. Re-run `prepare_data.py`.

`prepare_data.py` matches class folder names to `taxonomy.json`.

## Model

- **Architecture.** MobileNetV3-Large, starting from ImageNet weights and fine-tuned on the training photos:
  - 18 epochs, with the backbone frozen for the first 2.
  - Class-weighted loss with label smoothing, AdamW, cosine schedule.
  - Augmentation: crops, flips, rotation, colour jitter.
- **Checkpoint choice.** The checkpoint with the best validation macro-F1 is kept.
- **Calibration.** Temperature scaling (T in `models/cropguard-v1.json`), fitted on the validation set.
- **Unsure threshold.** Chosen on the validation set so that 95 % of correct answers pass it.
- **Export.** To ONNX (16.8 MB). The ONNX output was checked against PyTorch (largest difference 5e-6).
- **Training time.** About 8 minutes on an Apple M2.

## Service (`serve/app.py`)

`POST /predict` takes 1 to 6 photos as multipart field `photos`. It returns:

- top-3 classes, with English and Bangla names;
- the calibrated confidence;
- `unsure`;
- photo quality flags: `blurry`, `too_dark`, `too_bright`, `too_small`, `not_a_leaf`, `unreadable`;
- the model version.

The probabilities of all usable photos are averaged. `GET /health` reports the model name, version and classes. The service runs on CPU with onnxruntime; PyTorch is not needed at runtime. Set `VISION_TOKEN` to require a bearer token.

The backend calls the service from the `AnalyzeScan` job. The order of opinions is:

1. This model.
2. Nova's vision model, if this service is down.
3. The colour check.

## Commands

```bash
python3 -m venv .venv && .venv/bin/pip install torch torchvision onnx onnxruntime fastapi "uvicorn[standard]" python-multipart pillow numpy scikit-learn matplotlib pyarrow pytest httpx
# Put the AgML parquet files in data/raw/agml_bd/ (see Data above), then:
.venv/bin/python -I prepare_data.py          # builds data/processed/{train,val,test}
.venv/bin/python -I train.py --version v2    # trains, calibrates, evaluates, exports models/cropguard-v2.*
.venv/bin/python -m pytest -q tests          # service tests on the real model
.venv/bin/uvicorn serve.app:app --port 8100  # run locally; the backend needs VISION_URL=http://127.0.0.1:8100
```

### Retraining with officer labels

1. Run `php artisan agrinest:export-labels /tmp/labels`.
2. Copy the folder to `data/raw/folders/officer/`.
3. Run `prepare_data.py`.
4. Run `train.py --version v2`.

The exported `labels.csv` also records how often the officer agreed with the AI. Use that number in the pitch.
