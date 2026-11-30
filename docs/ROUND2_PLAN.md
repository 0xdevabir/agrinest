# AgriNest — Round 2 Plan (International AI Builders Congress 2026)

Written 30 Nov 2026. The final is on **26 Dec 2026**. Supporting research is in [`docs/research/`](research/):

1. [Market](research/01-bangladesh-market.md)
2. [Competitors & judging](research/02-competitors.md)
3. [Data / AI / infra](research/03-data-ai-infra.md)
4. [Codebase audit](research/04-codebase-audit.md)

> **Assumption:** we could not read the Round 2 brief or rubric, because cloudcampbd.com renders client-side. The aggregator listing says the team track wants a **"production-ready AI product"**. We plan against the usual AI-hackathon rubric: impact, AI depth, technical quality, usability, feasibility/scale, business model and demo. **When the official brief arrives, map every rubric line to a section of this doc and adjust.**

---

## 1. The one-line story

**AI takes the first look; the DAE officer gives the final word.**

AgriNest is Bangladesh's Bangla-first, map-first farm operating system:

- A farmer, or an agent working for them, draws the field on satellite imagery and scans a sick leaf.
- A model trained on **Bangladeshi field photos** gives an instant first look.
- The Sub-Assistant Agriculture Officer (SAAO) confirms or corrects it from a review queue.
- Every step is logged in a tamper-evident audit trail.
- That same field record drives weather-risk alerts, daily advice, a yield range and a market listing.
- Everything rolls up into a live national dashboard for the ministry.

**Why it wins:**

| Judge question | Our answer (with evidence) |
|---|---|
| Is the problem real and big? | 16.88M farm households. Up to 25% of crop is lost to pests. Tk 6,969 cr of crop damage in 2024 floods. About 1 SAAO per 1,300 households. 16123 gets only 92k calls/yr. Middlemen mark up chilli by 116%. |
| Is the AI real? | Our own classifier, trained on BD datasets (Dhan-Shomadhan, RiceLeafBD, BARI potato, jute). We report a **held-out field-photo macro-F1 with a confusion matrix**, not PlantVillage accuracy. A vision LLM acts only as a second opinion and Bangla explainer. |
| What happens when the AI is wrong? | An officer reviews every scan. Corrections are logged and become new training labels. Low confidence or an out-of-distribution image returns "unsure, sent to officer". |
| Is it production? | Live HTTPS at agrinest.webnest.app, CI on every push, automated deploys, backups, health checks, error tracking, a security-reviewed auth model, and a privacy-by-design consent log aligned with the 2025 data protection ordinance (PDPO). |
| Who pays? | Farmers use it free. Revenue comes from B2G licences per upazila (Farmer Card and the Smart Agriculture Market are 2026 programmes needing exactly this), B2B data for lenders and insurers, and a marketplace commission. No conflict of interest from selling pesticides. |
| Can it scale? | It fits the existing DAE hierarchy (farmer → agent → SAAO → district → national). Agent-assisted onboarding serves feature-phone and women farmers. SMS alerts. An offline PWA. |

## 2. Scope: what "done" looks like on 26 Dec

**Hero flow.** It must never break in the demo, and it must run in under 4 minutes.

1. Farmer Rahim (Rangpur) logs in. Bangla UI; the farm map shows his field polygon.
2. He scans a diseased rice leaf. The on-server model returns *ব্লাস্ট (Blast), 87%*, top-3 classes and an image-quality check in about 2 s. Bangla first steps cite BRRI/DAE, plus "confirm with your officer".
3. The officer's queue shows the scan. The officer approves it or corrects it to *Brown spot*. Rahim gets guidance in the app and by SMS.
4. The field turns amber on the map. The district risk layer and national dashboard update live.
5. The weather alert ("heavy rain in 48 h, skip urea") comes from Atlas forecast, with Open-Meteo as fallback.
6. YieldMax range drops after the diagnosis and partly recovers when the guidance is marked done.
7. Rahim lists 1.2 t of paddy. The quantity is capped by the yield estimate, and a live DAM price hint ("sell / wait") appears. A government buyer bids, they counter, and they accept.
8. The audit trail shows every step, and the hash chain verifies.

**Must be real, not mocked:**

- The trained model plus its evaluation report.
- Officer review.
- Weather.
- DAM prices, from a nightly ingest of real reports with a "cached" badge.
- SMS delivery through the team's gateway.
- Deployment, CI and backups.

**Honest about** (say this in the pitch):

- Yield baselines are reference values.
- NDVI is shown only where Sentinel-2 has cloud-free passes.
- Pilot numbers are small.

**Cut order if behind** (never cut the hero flow or security):

1. NDVI layer
2. Voice input (keep TTS output)
3. Offline scan queue (keep offline shell)
4. Insurance/lender export
5. Gamification polish

## 3. Workstreams (one agent each, disjoint file ownership)

Agents run in isolated git worktrees. The orchestrator merges each branch into `main` after tests pass, then pushes and deploys. **No agent touches the server or pushes.**

### WS1 — Platform security & data integrity

Owns:

- `backend/app/Http/Controllers/{Auth,Market,Dashboard,Oversight}Controller.php`
- `backend/app/Services/Presenter.php` (photo URLs)
- scan photo storage in `ScanController::store`
- new migrations for indexes, districts and consents
- `backend/config/{cors,sanctum}.php`
- `backend/database/seeders`
- `web/src/app/login/*`
- `web/next.config.ts`

Tasks:

1. **Demo mode safety.**
   - Demo accounts get random passwords.
   - A server-side `POST /auth/demo/{role}` works only when `DEMO_LOGIN=true`.
   - One-tap buttons render only when the API says demo is on.
   - No password appears in the client bundle.
   - The demo admin never sees non-demo users' PII.
2. **Private photos.**
   - Store on the private disk.
   - Strip EXIF/GPS and re-encode to JPEG ≤1600 px.
   - Serve through an authenticated, field-scoped route.
   - Delete files on scan or field delete.
   - Remove the `/storage` rewrite.
3. **Market concurrency.**
   - Lock and re-check the offer inside the accept transaction.
   - Make bid and offer duplicate checks atomic.
   - Status guards on close.
   - Audit bulk rejections.
4. **Districts.**
   - Canonical list of the 64 districts (+ divisions, upazilas for the pilot districts) in config/DB.
   - A select box in the UI.
   - Validation.
5. **Auth hardening.**
   - Token expiry plus refresh-on-use.
   - Per-phone login throttle.
   - Minimum password length 8.
   - BD phone format validation (`01[3-9]\d{8}`).
   - CORS limited to `APP_URL`.
   - Security headers.
6. Agents must get the farmer's consent before claiming them (OTP via WS4's SMS service, or farmer-side approval).
7. Migration adding FK and composite indexes.
8. Fix N+1 queries and paginate officer and national lists.
9. Tests for all of the above, plus concurrent accept.

### WS2 — DevOps, CI/CD, observability

Owns:

- `docker-compose.yml`
- `backend/Dockerfile`, `web/Dockerfile`, `backend/docker-entrypoint.sh`
- `.github/`
- `ops/`
- `.env.example`
- `web/package.json` (lint only)
- `web/eslint.config.*`

Tasks:

1. Bind the api and web ports to `127.0.0.1`. Set `SEED_DEMO` and `DEMO_LOGIN` to false by default. Complete `.env.example`.
2. Add a `queue` worker service (`QUEUE_CONNECTION=database`, retries, backoff).
3. Add a deep `/api/health` (DB, queue lag, disk, external API status) and `/api/health/live`.
4. **GitHub Actions CI:**
   - PHP tests on a **Postgres 17 service** (not SQLite)
   - Pint
   - `tsc`
   - ESLint
   - `next build`
   - Docker build
5. **Deploy workflow** on green `main`:
   - SSH to the server.
   - `cd /opt/webnest/agrinest && git pull && docker compose -p agrinest up -d --build`
   - Migrate.
   - Health-check, with rollback to the previous commit on failure.
   - It needs repo secrets, which the team adds.
6. **Backups:** nightly `pg_dump` + uploads tarball, 14-day rotation, a restore script and a tested restore drill.
7. Sentry (Laravel + Next) behind an env DSN. Structured JSON logs with request IDs.
8. A k6 smoke/load script for the hero endpoints, with target p95 under 800 ms on non-AI endpoints.

### WS3 — Crop Guard AI (hero)

Owns:

- `ml/` (new)
- the `vision` compose service definition (coordinate with WS2 at merge)
- `backend/app/Services/CropGuard.php`
- `backend/app/Services/NovaClient.php`
- `backend/app/Jobs/*Scan*`
- the AI parts of `ScanController`

**Wave 1 — the model.**

- Dataset scripts for Dhan-Shomadhan, RiceLeafBD, BARI potato, jute and PlantDoc. Record each dataset's licence.
- A class taxonomy mapped to Bangla names and BRRI/DAE prescriptions.
- Training script: timm EfficientNet-B0 or MobileNetV3, strong augmentation, class balancing.
- **Field-photo held-out evaluation:** macro-F1, a per-class confusion matrix and a reliability/calibration plot.
- Out-of-distribution / "not a leaf" rejection.
- ONNX export.
- A `ml/serve` FastAPI + onnxruntime CPU service: `/predict` returns top-3 classes, confidence, quality flags and model version.
- A model card.

**Wave 2 — integration.**

- The scan request returns immediately with `status=analyzing`.
- A queued job calls the vision service (primary). Nova vision gives a second opinion and writes the Bangla explanation.
- The colour-rules heuristic remains only as a last resort, clearly labelled.
- Idempotency key on scan submit.
- Officer corrections are exported as labelled data (`php artisan agrinest:export-labels`).
- A model-version field on scans.
- Tests with a fake vision service.

### WS4 — Real data & reach

Owns:

- new `backend/app/Services/{Prices,OpenMeteo,Sms,Ndvi}*.php`
- new commands in `routes/console.php` (append only)
- new controllers for prices and alerts
- `backend/app/Services/WeatherSync.php`
- `backend/config/agri.php` (prices section)

Tasks:

1. **DAM price ingest.**
   - Nightly command fetching the DAM daily report. It must tolerate the broken TLS chain and outages.
   - Parse with validation.
   - `market_prices` table.
   - Seed history from AgriPriceBD.
   - `GET /prices?commodity&district` returns the latest value, the 7/30-day trend, a "last updated" time and a cached flag.
   - A sell/wait hint rule.
2. **Open-Meteo fallback** when Atlas weather fails, plus a circuit breaker. **NASA POWER** history for yield baselines.
3. **SMS service.**
   - Driver interface with `log` (dev) and the team's gateway (env creds).
   - Bangla Unicode segmenting.
   - Opt-in check.
   - Send log table.
   - Wired to: officer verdict, severe weather risk, offer events.
4. **Consent (PDPO).**
   - `consents` table: purpose, version, granted/withdrawn and timestamps.
   - API.
   - Withdraw-and-delete flow.
5. Listings capped by the YieldMax estimate.
6. (Stretch) A Copernicus NDVI statistical time series per field behind `COPERNICUS_*` env vars.

### WS5 — Farmer UX: PWA, offline, Bangla, accessibility

Owns:

- `web/public/*`
- `web/src/components/*` (except the login page)
- `web/src/lib/*`
- new `web/src/app/(app)/prices`, `consent` and settings pages

Tasks:

1. Client-side photo compression to about 1600 px JPEG before upload, with an upload progress indicator.
2. **Service worker:**
   - Offline app shell.
   - Cached last-seen field and dashboard data.
   - Offline scan queue (IndexedDB, background sync).
   - PNG and maskable icons at 192 and 512 px.
3. Convert `public/crops` and `public/marks` (about 18 MB) to WebP at sized variants.
4. "Analyzing…" scan state that polls for the async result. Officer-verdict and model-confidence UI with top-3 classes.
5. Bangla TTS: a "listen" button on advice and guidance (Web Speech `bn-BD` voice, falling back to server TTS if WS4 adds one).
6. A Bangla fallback for every error. Accessibility: labels, keyboard access and a contrast pass.
7. Prices page plus the sell/wait hint, and consent screens. These are wired to WS4's APIs in wave 2.

### Wave 2 — Winning features (started 30 Nov)

These features build on the same Farmer → Field → Scan record. Each one has its own agent and worktree, and adds new files plus one nav entry.

| Feature | What it does | Why judges care |
|---|---|---|
| **Krishi Bondhu** (কৃষি বন্ধু) — Bangla voice assistant | The farmer speaks a question in Bangla. The answer is grounded in a curated BRRI/DAE/BARI knowledge base and the farmer's own field context (crop, stage, weather, last verdict, price). It cites sources, never gives doses, and offers one tap to ask the officer, who answers through an officer question queue. If Nova is down, it serves a labelled cached answer. | Visible AI depth (RAG + LLM + guardrails), and it works for low-literacy users. Keeps the "AI first, officer final word" promise. |
| **Outbreak Radar** (রোগ সতর্কতা রাডার) | Finds space–time clusters of officer-verified diagnoses, scores them with explainable weather-favourability rules (blast, brown spot, BLB, late blight), and alerts nearby farmers by SMS and in-app. Adds an officer/national map layer and a district risk forecast. | Turns individual scans into national disease surveillance. The headline B2G value for DAE. |
| **Disaster Shield** (দুর্যোগ সুরক্ষা) | An officer declares a flood or cyclone event. Farmers report damage in two taps (field, % loss, photo). Officers verify. The system produces an audited upazila damage report (CSV and printable Bangla form) with a tamper-evident hash, for DAE rehabilitation and index insurers. | Bangladesh's 2024 floods cost Tk 6,969 crore in crop damage. This replaces slow paper assessment. |
| **Krishi Passport** (কৃষি পাসপোর্ট) | A farmer-owned, consented record: fields, seasons, yields, verified care and sales, plus a transparent reliability score that is explicitly not a credit decision. Farmers share it through expiring links and a QR code; the snapshot is HMAC-signed and verifiable, and there is a lender JSON API. | Opens up formal credit and insurance. The B2B revenue stream (banks, MFIs, insurers). |
| **Wave 2 UX** | Prices page with sell/hold hint, consent and delete-my-data, alerts inbox, farmer claim approval, pagination, X-Locale/429 handling, and a "More / আরও" nav menu. | Completes the WS4/WS1 APIs end to end. |

Deferred until the WS3 merge: **Officer Copilot**, which adds an AI-drafted verdict and an urgency-sorted review queue.

Updated demo arc: scan → AI first look → officer verdict → the **Outbreak Radar** lights up and neighbours get SMS → Rahim asks **Krishi Bondhu** by voice → yield → market sale → **Krishi Passport** shared with a lender by QR. Backup story: **Disaster Shield** flood report.

### WS6 — Pitch, demo, evidence (wave 3, from 16 Dec)

- Demo seed story: Rahim (Rangpur), an officer, a government buyer, with realistic history.
- 4-minute script.
- Deck (problem → loop → live demo → AI evaluation → architecture → business model → traction → ask).
- Backup video.
- Impact metrics page.
- One-page technical brief for the judges.

## 4. Timeline (today → 26 Dec)

| Dates | Wave | Exit gate |
|---|---|---|
| 30 Nov – 1 Dec | Research, plan, repo cleanup *(done)* | Plan in repo |
| 1 – 7 Dec | **Wave 1:** WS1 security, WS2 CI/CD, WS3 model training, WS4 data services, WS5 PWA | **Gate A:** live site hardened (ports closed, demo safe, private photos), CI green, first model with eval report |
| 8 – 15 Dec | **Wave 2:** async AI scan integration, prices UI, SMS on verdicts and alerts, consent, offline scan queue, TTS | **Gate B:** hero flow end to end on production with the real model and real SMS |
| 16 – 21 Dec | **Wave 3:** field pilot data, officer-correction retrain, load test, accessibility and Bangla polish, WS6 | **Gate C:** pilot metrics, p95 targets met, backup restore tested |
| 22 Dec | **Code freeze.** Only demo-breaking fixes after this | Tagged `v1.0.0` deployed |
| 22 – 25 Dec | Deck, video, 3 full rehearsals on venue-like network (phone hotspot) | Demo under 4 min, zero stalls |
| 26 Dec | Final at DIU Smart City | 🏆 |

## 5. Team-only tasks (agents can't do these; start now)

1. **Get the official Round 2 brief and rubric** from the organisers or participant dashboard. Paste them into `docs/ROUND2_BRIEF.md`.
2. **Field pilot (highest-value evidence).**
   - Use 1 union in Rangpur or Bogura, plus 1 coastal union if possible.
   - Target **20–50 farmers, 1–2 SAAOs**, real fields drawn, **≥200 real leaf photos** labelled by the officer.
   - These photos become our held-out evaluation set and our traction slide.
3. **A letter or quote from a DAE Upazila Agriculture Officer or SAAO** supporting the officer-review workflow.
4. **Credentials:**
   - SMS gateway API details (provider name, endpoint, key, sender ID; non-masked is fine).
   - Copernicus Data Space account.
   - Google Flood Forecasting API waitlist.
   - Sentry DSN.
5. **Domain** for the demo (currently `agrinest.webnest.app`).
6. **GitHub repo secrets for auto-deploy:** `DEPLOY_HOST`, `DEPLOY_USER`, `DEPLOY_SSH_KEY`. Use a **dedicated deploy key**, not a personal key.
7. Partnership outreach (one email each): Green Delta Insurance (index insurance), iFarmer or a UDC entrepreneur (agent channel), BRRI (prescription validation).

## 6. Production standards (definition of done for every PR)

- Tests added or updated. CI green on Postgres. No new N+1 queries.
- Every user-facing string goes through `t(bn, en)`, Bangla first. Backend errors are translatable.
- No secrets in code or the client. Every external call has a timeout, retries with backoff, a cached fallback and a visible "cached/offline" badge (hard rule 5).
- Chemical advice cites BRRI/DAE and says "confirm with your local officer" (hard rule 6).
- Privacy:
  - Photos are private and EXIF-stripped.
  - Phone numbers are never shown to roles that don't need them.
  - Aggregate and public views are at upazila granularity.
- Every state change is audited.

## 7. Business model (pitch slide)

| Stream | Customer | Price idea | Why they pay |
|---|---|---|---|
| Officer workspace + oversight dashboard | DAE / MoA (Farmer Card, PARTNER, Smart Agri Market) | Licence per upazila per year | Each SAAO covers about 1,300 households; triage multiplies reach. Audit trail = accountability. |
| Field and risk data | Agri lenders (Tk 60,000 cr FY27 target), insurers (Green Delta, SBC) | Per-field report / API | Underwriting and index-insurance basis risk |
| Marketplace | Buyers, government procurement | 1–2% commission on accepted deals | Direct sourcing; farmer price transparency |
| Donor pilots | IFAD Innovatech 2.0, GREEN, FAO | Grants | Fills the extension gap left after USAID's exit |

**Farmers never pay.** Willingness to pay in Bangladesh is about USD 0.27 per clinic visit, so a farmer subscription model fails.

## 8. Metrics we will show

- **Model quality:** macro-F1 on held-out BD field photos, per-class recall, and the share of scans routed as "unsure".
- **Human-in-the-loop:** officer agreement rate with the AI, and median time from scan to verdict.
- **Reliability:** uptime (monitor), p95 API latency, error rate (Sentry), backup restore time.
- **Pilot:** farmers onboarded, fields mapped, scans, verdicts, SMS delivered, listings and deals.

## 9. Risks

| Risk | Mitigation |
|---|---|
| Model underperforms on real photos | Show the honest evaluation numbers. The officer loop is the safety net. Retrain on pilot labels in wave 3. |
| Venue network fails | PWA offline shell, a pre-warmed demo, a phone hotspot and a backup video |
| Nova/Atlas key outage | Own classifier (no external dependency), Open-Meteo fallback, cached tiles |
| Shared server incident | Commands scoped to the `agrinest` compose project, backups before every deploy, deploy health-check with rollback |
| Rubric differs from our assumption | §0 action: get the brief, remap |
| Agents conflict | Disjoint file ownership (§3), orchestrator merges with tests between merges |
