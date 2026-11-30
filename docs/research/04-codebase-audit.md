# Production-readiness audit — AgriNest @ e3457b1

Audited 30 Nov 2026 (read-only).

## Baseline checks

- Backend tests: **28/28 pass** (194 assertions). They run on in-memory SQLite (`backend/phpunit.xml:26-27`).
- `tsc --noEmit`: clean.
- `next build`: passes. Shared JS is 102 kB; the largest route loads 128 kB on first load.
- There is **no ESLint config and no CI.**

## Live deployment findings (agrinest.webnest.app)

- **The API and web ports are bound to `0.0.0.0`.** Anyone can reach `http://<server-ip>:8010/api/health` and `:5183` directly, which bypasses nginx and TLS.
- **`SEED_DEMO=true` in production.** The national-admin demo account uses the password `password`, and the login page has a one-tap button for it.

## Architecture (as built)

**Data model.** The schema is in `backend/database/migrations/0001_01_01_000000_create_agrinest_tables.php`. Tables:

- users (role, district, agent_id, xp)
- fields (GeoJSON boundary, health, weather JSON, risk)
- crop_cycles
- scans (`ai` JSON)
- scan_photos
- guidance
- xp_events
- listings, buy_posts, offers (with `turn_user_id`), offer_rounds
- audit_logs: HMAC hash chain; a Postgres trigger blocks UPDATE and DELETE

**Authorization.** There are no Policies. Each controller checks access inline with `abort_unless` plus `Field::scopeVisibleTo/isManagedBy` (`app/Models/Field.php:60-78`):

- farmer: own fields
- agent: fields of their assigned farmers
- officer: fields where the district string matches exactly

**Crop Guard** (`ScanController::store`):

1. Validates 1–6 photos.
2. Stores them on the **public** disk.
3. Calls `CropGuard::analyze` **synchronously**. This sends up to 4 full-size photos to Nova `nova_g` with a 60 s timeout.
4. If Nova fails, falls back to a 48×48 colour-pixel heuristic (`source: color-rules`, confidence 0.2–0.55).

An officer then reviews the scan; the verdict creates Guidance and overrides field health.

**Weather.**

- Atlas forecast, cached 30 min on a ~1 km grid; the last good value is kept on failure.
- Fixed risk thresholds (`Agronomy.php:54-88`).
- Hourly scheduler sync.

**Advice and yield.** Rule-based from `config/agri.php`, whose header says its values are approximate. Yield is calculated as:

```
config t/ha × area × health factor × weather factor × learned ratio from past harvests
```

**Market.** Listings and buy posts with alternating counter-offers. Prices are fixed config values (no live DAM). Listings are **not** capped by yield.

**Audit and Game.** Audit uses an advisory-locked HMAC chain keyed by APP_KEY, with CSV export protected against formula injection. Game XP is idempotent.

## Security

| Severity | Issue | Where |
|---|---|---|
| Critical | Demo accounts, including the admin, are seeded and have one-tap buttons in production | `docker-compose.yml:39`, `docker-entrypoint.sh:9-11`, `DatabaseSeeder.php`, `web/src/app/login/page.tsx:11-17,112-123` |
| Critical | Scan photos are reachable without auth via `/storage/*` (public disk, Caddy static, Next rewrite). EXIF/GPS is not stripped. Files are orphaned on delete. | `ScanController.php:32`, `Presenter.php:94`, `web/next.config.ts:9`, `backend/Dockerfile:20` |
| High | An agent can claim any unassigned farmer in their district by phone number, with no consent | `DashboardController.php:101-118` |
| High | District is free text, so officers miss fields and queues can be spammed | `AuthController.php:26`, `login/page.tsx:92` |
| High | Double-accept race: the offer row is not locked or re-checked inside the transaction | `MarketController.php:147-171` |
| Med | `bid` / `sellToPost` duplicate checks are not atomic; close does not check status | `MarketController.php:60-123` |
| Med | Tokens are kept in `localStorage` and never expire; no security headers; CORS is `*` | `web/src/lib/api.ts`, `config/sanctum.php:53` |
| Med | No password reset or OTP, so farmers created by an agent can never log in | `DashboardController.php:113-118` |
| Med | Scans are capped at 30/min × 6 × 8 MB, so one user can fill the disk | `AppServiceProvider.php:31` |
| Med | Audit gaps: TRUNCATE is not blocked; tail deletion is undetectable; bulk `update()` offer rejections are not audited; the HMAC key is APP_KEY | `Audit.php`, `MarketController.php:64,91,165` |
| OK | No SQL injection found (all raw queries use bindings), no XSS sinks, low mass-assignment risk, IDOR checks present | |

## Reliability

- **Everything runs in the request.** `QUEUE_CONNECTION=sync` and there are no Jobs, so Nova (up to 60 s) and the Atlas geocode and forecast calls block the request.
  - **Confirmed failure:** Next's proxy times out at 30 s while the backend still saves the scan. The user retries and creates duplicates.
- **No retries or circuit breaker.** Hourly weather sync is serial per field with a 10 s timeout each.
- **Unbounded tile cache.**
- **`/api/health` does not touch the DB.**
- **Photos:** stored on a local volume only. The client does no compression, so a scan can be up to 48 MB.
- **Missing FK indexes:** Postgres doesn't create them automatically. Missing on:
  - `fields.farmer_id`
  - `crop_cycles.field_id`
  - `scans.field_id`, `scans.submitted_by`, `scans.reviewed_by`
  - `scan_photos.scan_id`
  - `guidance.field_id`, `guidance.officer_id`
  - `listings.farmer_id`
  - `offers.*_id`
  - `offer_rounds.offer_id`
  - `users.agent_id`
- **N+1 queries:**
  - `Presenter::offer` triggers about 6 queries per offer on the market board.
  - `estimateYield` runs once per field on the farm and national dashboards.
- **Unpaginated** officer and national lists.

## Quality

- **Untested:**
  - the Nova success path
  - upload rejection
  - guidance
  - addFarmer
  - market close/reject
  - concurrent accept
  - the weather command
  - anything Postgres-specific
  - the frontend
- **Bangla coverage:** backend errors and validation messages are English only (there is no `lang/bn`), and the web fallback error is English.
- **PWA:** no service worker; only a single SVG icon.
- **Images:** about 18 MB of unoptimised JPEGs in `public/crops` and `public/marks`.
- **Accessibility:** login inputs have no labels; photo removal is not keyboard-accessible.

## Prioritized gaps

Effort: **S** = small, **M** = medium, **L** = large.

### P0: before judges touch it

1. Demo mode safety and the public-port lockdown. **(S)**
2. Private photos, EXIF strip and authenticated photo route. **(M)**
3. Async scan pipeline plus an idempotency key. **(M)**
4. Offer accept lock. **(S)**
5. District list. **(S–M)**
6. Real health check, CI and backups. **(M)**

### P1

- FK indexes **(S)**
- Queue worker, retries and circuit breaker **(M)**
- Client photo compression **(S)**
- Disk-fill caps **(S)**
- Token expiry, phone throttle and OTP reset **(M–L)**
- CORS **(S)**
- Audit hardening **(M)**
- N+1 fixes and pagination **(M)**
- Backend Bangla messages **(M)**
- Missing tests **(M)**

### P2

- Offline service worker and icons **(L)**
- Image optimisation **(S)**
- Tile-cache eviction **(M)**
- Accessibility **(S)**
- Live DAM prices and yield-capped listings **(M)**
- Laravel Policies **(M)**
