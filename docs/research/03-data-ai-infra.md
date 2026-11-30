# Data sources, AI models and infrastructure

Researched 30 Nov 2026.

- **[UNVERIFIED]** means we couldn't confirm it from a primary source.
- **[VERIFY]** means sources conflict or the figure may be out of date.
- Check prices on the vendor's own page before you quote them.

## 1. Crop disease AI

### Datasets

| Dataset | Content | Link | Notes |
|---|---|---|---|
| **Dhan-Shomadhan** (DIU 2021) | 1,106 rice-leaf images, 5 diseases: brown spot, leaf scald, blast, tungro, sheath blight | [Mendeley](https://data.mendeley.com/datasets/znsxdctwtt), [paper](https://arxiv.org/pdf/2309.07515) | Field photos plus white-background shots. Check the licence. |
| **RiceLeafBD** | 2,545 field images, 5 classes | [Mendeley](https://data.mendeley.com/datasets/sjkptpgv79/1), [paper](https://arxiv.org/pdf/2501.08912) | Reported accuracy: MobileNetV2 89.75%, EfficientNetV2 91.5%. Realistic numbers for field photos. |
| **Potato Leaf Disease** (BARI Chattogram) | 804 field images, 6 classes | [Mendeley](https://data.mendeley.com/datasets/d5b3fzpw3g/1) | |
| **Jute Leaf Disease** | 900 images, 3 classes | [Mendeley](https://data.mendeley.com/datasets/5294gb7b5p) | |
| **BD vegetables** | 6 vegetables | [Mendeley](https://data.mendeley.com/datasets/n67gctmjyj/3) | |
| **PlantDoc** | 2,569 field images, 30 classes | [Roboflow](https://public.roboflow.com/object-detection/plantdoc), CC BY 4.0 | Good test of how well a model generalizes to new photos. |
| **PlantVillage** | 54k lab images | **[UNVERIFIED]** licence | Lab backgrounds inflate accuracy, and it doesn't carry over to the field ([CEUR](https://ceur-ws.org/Vol-4300/paper07.pdf)). |

### Starting models

- [`Huyt/rice-leaf-disease-efficientnet-b0`](https://huggingface.co/Huyt/rice-leaf-disease-efficientnet-b0): timm, 17 rice classes.
  - The author reports 97.1% accuracy and 0.947 macro-F1 on their own split.
  - The model card warns it is unreliable on images unlike its training data (out-of-distribution).
  - It's PyTorch only, so we export it to ONNX ourselves.
- We found no ready-made ONNX or TF.js rice model.

### Plan

1. Fine-tune EfficientNet-B0 or MobileNetV3 on BD rice, potato and jute images.
2. Export to ONNX.
3. Run inference on the server with onnxruntime. Later, also in the browser with ONNX Runtime Web so scans work offline.
4. Report accuracy on a held-out set of **field photos only**.
5. Add a "not a leaf / unknown" threshold for images the model wasn't trained on.

### Vision-LLM fallback

- Zero-shot vision LLMs score below supervised models on crop disease. The best (Gemini-3 Pro) reached about 62% on multiple-choice questions across 27 agricultural datasets ([arXiv 2512.15977](https://arxiv.org/abs/2512.15977v1)).
- **Use the vision LLM as a second opinion and to explain results in Bangla, not as the main classifier.**

## 2. Bangla language AI

### LLMs

- **Claude** (Anthropic table):

  | Model | Input / output per M tokens |
  |---|---|
  | Haiku 5.5 | $0.10 / $0.50 |
  | Sonnet 5.5 | $2 / $10 |
  | Opus 5.5 | $4 / $20 |

  All three support vision.
- **Gemini Flash:** $0.75 / $3.75 per M tokens until 31 Dec 2026, then $1.50 / $7.50. **[VERIFY]**
- There's no independent benchmark of Bangla agricultural answers, so test each model on 50–100 real farmer questions ourselves.
- **Open models:**
  - [TigerLLM](https://huggingface.co/md-nishat-008/TigerLLM-1B-it) (ACL 2025).
  - Hishab [TituLLMs](https://huggingface.co/hishab).
  - Both are good enough for offline classification but weaker than the frontier APIs for writing advice.

### Speech

- **Azure TTS:** has `bn-BD` neural voices **NabanitaNeural** and **PradeepNeural**. Azure STT `bn-BD` support is **[VERIFY]**.
- **Google TTS:** `bn-IN` voices only.
- **Open-source ASR:**
  - [arif11/bangla-ASR-v2](https://huggingface.co/arif11/bangla-ASR-v2): Whisper-small, about 36.5% WER, Apache-2.0.
  - bengaliAI Whisper-medium fine-tunes.
  - Hishab `titu_stt_bn_fastconformer`.
  - Dialects lower accuracy.

## 3. Weather and climate

- **BMD / BAMIS:**
  - Bulletins are published as pages and PDFs. There's no public API.
  - BMD station data costs money ([dataportal.bmd.gov.bd](https://dataportal.bmd.gov.bd/)).
  - → Link to and cite BAMIS rather than integrating it.
- **Open-Meteo:**
  - No key needed. Free for non-commercial use: 10k calls/day, 5k/hour, 600/minute ([terms](https://open-meteo.com/en/terms)).
  - → Cache by grid cell. **This is the fallback when Atlas weather is down.**
- **NASA POWER:** free daily agroclimatology data (`community=AG`) from 1981, about 55 km resolution ([docs](https://power.larc.nasa.gov/docs/services/api/temporal/daily/)). → Historical baselines for YieldMax.
- **Flood:**
  - Google Flood Forecasting API: covers BD, CC BY 4.0, waitlist plus key ([docs](https://developers.google.com/flood-forecasting)). **Apply now.**
  - FFWC/BWDB: endpoints `api.ffwc.gov.bd` and `api3.ffwc.gov.bd` exist but aren't documented **[UNVERIFIED]**. Contact: api.support@bwdb.gov.bd.
- **Salinity (SRDI):**
  - There's no downloadable GIS layer; the data sits in Upazila Nirdeshika PDFs.
  - → Hand-digitize the salinity class for about 20 coastal demo upazilas and email SRDI for the layers.
- **Heat index:** compute it ourselves (NOAA Rothfusz) from temperature and humidity.

## 4. Remote sensing (Sentinel-2 NDVI)

- **Copernicus Data Space (Sentinel Hub APIs):**
  - Free tier: 10,000 processing units/month, 300/minute ([quotas](https://documentation.dataspace.copernicus.eu/Quotas.html)).
  - The Statistical API gives a per-polygon NDVI time series cheaply.
  - The evalscript must output `dataMask`.
  - **Best production option.**
- **Google Earth Engine:** non-commercial tiers since Apr 2026. Commercial use is billed, so it's a risk for a product.
- **Planetary Computer:** the STAC API still serves `sentinel-2-l2a`, but with no long-term guarantee. Fallback only.
- **Caveats:**
  - BD plots under 0.1 ha are close to the 10 m pixel size, so show a "small field: noisy" badge.
  - Monsoon cloud cover leaves gaps from June to September. Mask with SCL; Sentinel-1 SAR is a later option.

## 5. Market prices

- **DAM** has no public API.
  - Its 40-year database disappeared from the website ([Prothom Alo](https://en.prothomalo.com/bangladesh/5pykdwn2cs)).
  - Daily PDF reports are still published.
  - `dam.gov.bd` has a broken TLS chain, so the scraper must tolerate it.
- **AgriPriceBD** ([Mendeley](https://data.mendeley.com/datasets/bkmxnrn3hn)): 5 years of history for 5 commodities, extracted from DAM PDFs. → Use it to seed history.
- **TCB** daily Dhaka retail prices **[UNVERIFIED]**. **FAO GIEWS FPMA** has Dhaka rice and wheat series **[UNVERIFIED]**.
- **Plan:**
  1. Nightly job fetches the DAM page or PDF.
  2. Extract the table (with an LLM if needed), validate it, and upsert into Postgres.
  3. Show a "last updated" time and a "cached" badge.

## 6. Reaching farmers

- **SMS:**
  - BTRC floor price is Tk 0.19/SMS to aggregators ([Daily Star](https://thedailystar.net/node/3731551)).
  - Retail: non-masked about Tk 0.31–0.40, masked (custom sender ID) about Tk 0.56–0.64 ([sms.net.bd](https://sms.net.bd/Pricing)).
  - Bangla is Unicode, so each segment holds 70 characters.
  - A masked sender ID needs approval, which takes days to weeks. **Use non-masked for the demo.**
- **USSD / short codes:** need BTRC allocation, which won't happen within the hackathon. → Partner with 16123 instead.
- **WhatsApp:** about $0.0043 per utility template in BD from 1 Oct 2026 **[VERIFY]**.

## 7. Hosting

- Bangladesh has no hyperscaler region. Dhaka to Singapore is about 60–120 ms.
- **Our case:**
  - AgriNest already runs on the team's VPS (Ubuntu 24.04, 8 vCPU, 23 GB, nginx with a Cloudflare origin cert) at `agrinest.webnest.app`.
  - That's enough for ONNX CPU inference.
  - The server is shared with other production apps, so **every operation must be scoped to the `agrinest` compose project.**
- **Object storage:** Cloudflare R2 has 10 GB free and no egress fees, and it works with Laravel's `s3` driver. It's optional at our scale; private local disk plus backups is fine.
- **Observability:**
  - Sentry free tier (Laravel and Next SDKs).
  - Uptime Kuma (the server already runs a monitor container).
- **CI/CD:**
  1. GitHub Actions runs the checks.
  2. On green `main`, SSH in, `git pull`, `docker compose up -d --build`, migrate, then a health check.

## 8. Compliance

**Bangladesh Personal Data Protection Ordinance 2025** (No. 61, gazetted 6 Nov 2025) and its amendment (No. 23 of 2026, 5 Feb 2026):

- Blanket data localisation was dropped. "Restricted" data and critical information infrastructure data need a synchronised copy inside Bangladesh.
- Consent must be specific, informed and withdrawable. Consent buried in the terms and conditions isn't enough ([bd-scl](https://bd-scl.com/insights/personal-data-protection-ordinance-2025-compliance.html)).
- Whether phone numbers, GPS polygons and photos count as "restricted" is **[UNVERIFIED]**.

**What we build:**

- Separate Bangla consent toggles for: SMS contact, field location, and photo use for model training.
- A `consents` log table with user, purpose, version and time.
- A withdraw-and-delete flow.
- Strip EXIF and GPS data from photos.
- No exact coordinates in public or aggregate endpoints; upazila level only.
- A documented "BD-resident copy" option in case the data is classed as restricted.

## Recommended stack

| Component | Choice | Monthly cost |
|---|---|---|
| Compute | Existing VPS, `agrinest` compose project behind nginx | $0 (already paid) |
| DB | Postgres 17 in compose + nightly `pg_dump` (+ off-box copy) | $0 |
| Photos | Private local disk (R2 optional) | $0 |
| Disease classifier | EfficientNet-B0/MobileNetV3 on BD data → ONNX, CPU inference service | $0 (train on Colab/Kaggle) |
| Vision second opinion + Bangla advice | Nova (existing key), with an LLM fallback | Usage |
| Voice | Azure TTS `bn-BD`, or browser speechSynthesis as a fallback | ~$0–10 |
| Weather | Atlas, with Open-Meteo fallback; NASA POWER history | $0 |
| Flood | Google Flood API (waitlist) + FFWC bulletins | $0 |
| NDVI | Copernicus Statistical API | $0 |
| Prices | Nightly DAM scraper + AgriPriceBD seed | ~$1 |
| SMS | Team's BD SMS gateway (non-masked) | ~Tk 0.35–0.65 per segment |
| Errors / uptime | Sentry free + uptime monitor | $0 |
| CI/CD | GitHub Actions → SSH deploy | $0 |

**Start now (these have lead times):**

- Google Flood API waitlist
- SMS masked sender-ID registration
- Copernicus account
- Email to SRDI
- Email to BWDB about FFWC access
