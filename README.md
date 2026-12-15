# AgriNest

A map-first farming platform for Bangladesh. Farmers see their own land on satellite imagery, agents add land and photos for farmers who don't use phones, and officers review a whole area from one map instead of visiting 15–20 plots a day. Bangla by default (Hind Siliguri), with an English toggle.

## Who does what

| Role | Home screen | Can do |
|------|-------------|--------|
| **Farmer** | Their land on the map | Mark land, record crops, send photos, follow guidance, sell, keep a cost diary, see incentives |
| **Agent** | Today's visits | Add farmers and land, take photos on their behalf |
| **Officer** | Area map with filters | Open any land, review scans with a drafted reply, send personal guidance and area SMS advisories, run incentive distribution |
| **National admin** | Nationwide totals | Monitor crops, sales, districts and officer performance (read-only, no individual farmer data) |
| **Government / broker** | Market | Post what they want to buy, bid, negotiate |

## Features

- **Crop Guard**: photos get a first look from our own rice-leaf model (`ml/`, macro-F1 0.756 on held-out Bangladeshi field photos), with Nova and a colour check as fallbacks. Every scan stays in the officer's review queue, and the officer's diagnosis becomes training data. The first look is only a hint.
- **Climate Smart**: weather from Atlas for each land, with risk flags on the map.
- **Precision Farm**: what to do today, based on crop stage, weather and the land's history.
- **YieldMax**: expected yield and crop potential for each growth phase. It uses the land's past seasons as they build up.
- **Farm Market**: farmer listings, buy posts, bids, counter-offers and accepted deals.
- **Fertilizer calculator**: kg of urea, TSP, MoP, gypsum and zinc for a field's area, from the cited BRRI recommendation in `backend/config/fertilizer.php` (Boro rice only for now; other crops show no plan rather than a guess). Urea is split by days after transplanting.
- **Farm diary**: costs and income per season, profit per bigha. Deals closed in the market count as verified income, and the totals go into the Krishi Passport.
- **Officer Copilot**: when an officer opens a scan, a draft verdict and message is ready, built from the diagnosis, the land's recent scans and the weather. The officer edits or sends it. It never contains doses.
- **Area advisories**: officers send one SMS to the farmers in their area, filtered by crop, union and risk; the app shows the count first. Five a day per officer, and farmers who refused SMS still get it in the app only.
- **Incentive distribution**: a district officer opens a program (crop, area, land size limits, items). The eligible list comes from the land record, land added just before the program is flagged, the officer approves, and a handover counts only when the farmer reads out the code sent to their phone. The list exports to CSV.
- **Local units**: area in acres, bigha or decimal, weight in kg or maund (profile setting).
- **SMS sign-in**: farmers can sign in or reset their password with a 6-digit SMS code (5 minutes, 5 tries, hashed).
- **Game layer**: XP and levels for scans and completed guidance. Crop markers show season progress as a ring and health as a colour.

Crop stages, yields and prices are approximate reference values, not measured data. Chemical advice cites BRRI/DAE and tells the farmer to confirm with their local officer.

## Run it

Requires Docker with Compose v2.

```bash
cp .env.example .env     # then fill it in; the file explains APP_KEY
docker compose up --build
```

Open http://localhost:5173. If 5173 or 8000 is already taken, set `WEB_PORT` or `API_PORT` in `.env`.

The first boot migrates the database and seeds demo data. `docker compose down` keeps the data; `docker compose down -v` deletes it. To reset the demo:

```bash
docker compose exec -T api php artisan migrate:fresh --seed --force
```

## Demo accounts

Demo accounts get a random password on every seed, so nobody can sign in to them with a password. Use the one-tap demo buttons on the login page (only when `DEMO_LOGIN=true`), or sign in with an SMS code: with `SMS_DRIVER=log` outside production, the login page shows the code. Set `SEED_DEMO=false` and `DEMO_LOGIN=false` for any real deployment.

| Role | Phone |
|------|-------|
| Farmer (Abir, 20 acres) | 01700000001 |
| Agent | 01700000002 |
| District officer (Mymensingh) | 01700000003 |
| Upazila officer (Trishal) | 01700000024 |
| Union officer / SAAO (Dhanikhola) | 01700000025 |
| Government buyer | 01700000004 |
| Farmer (Rahim) | 01700000005 |
| Broker | 01700000006 |
| National admin | 01700000007 |

Real government accounts are created on the server, never through sign-up:

```bash
php artisan agrinest:provision admin 01XXXXXXXXX "Full Name" --organization="Ministry of Agriculture"
php artisan agrinest:provision officer 01XXXXXXXXX "Full Name" --district=Rajshahi                                   # district officer (DD)
php artisan agrinest:provision officer 01XXXXXXXXX "Full Name" --district=Rajshahi --level=upazila --upazila=Paba     # UAO
php artisan agrinest:provision officer 01XXXXXXXXX "Full Name" --district=Rajshahi --level=union --upazila=Paba --union=Harian   # SAAO
php artisan agrinest:provision buyer 01XXXXXXXXX "Full Name" --district=Dhaka --organization="Directorate General of Food"
```

Officers see only land in their area. A union officer (SAAO) sees one union, an upazila officer (UAO) their upazila, and a district officer the whole district. Farmers and agents enter the upazila and union, and can correct them on a field. The demo has all three officer levels. Land without an upazila or union is visible only to the district officer, whose dashboard counts it; `php artisan agrinest:fields:locate` fills the gaps from the farmer's profile, then from Atlas.

Sign-up offers only broker and company buyers. Government buyers are created with the command above.

Scan photos are private: they are stored without EXIF/GPS and served only through short-lived signed links. On upgrade, `php artisan agrinest:scans:privatize` (run by the container entrypoint) moves older photos off the public disk.

## Environment

| Variable | Purpose |
|----------|---------|
| `APP_KEY` | Laravel encryption key (required) |
| `DB_PASSWORD` | Postgres password (required) |
| `ATLAS_API_KEY` | Map tiles, search, directions and weather. Used only on the server |
| `VISION_URL`, `VISION_TOKEN`, `VISION_CROPS` | Crop Guard model service (defaults to the `vision` container) and the crops it was trained on (`rice`). Without it, or for other crops, scans use Nova, then a colour check |
| `NOVA_API_KEY` | AI second opinion when the model service is down. Without a working key, scans use a colour check and are labelled as such |
| `SEED_DEMO` | Create demo accounts on first boot |
| `WEB_PORT`, `API_PORT` | Host ports (defaults 5173, 8000) |

## Layout

```
backend/                 Laravel 13 API (PHP 8.4, Sanctum, FrankenPHP)
  app/Services/          AtlasClient, NovaClient, CropGuard, Agronomy, WeatherSync, Game,
                         Otp, Fertilizer, FarmLedger, ReviewCopilot, BroadcastAudience, IncentiveEligibility
  config/fertilizer.php  Cited fertilizer recommendations (verify with an agronomist before adding crops)
  routes/api.php         All HTTP routes
  tests/Feature/         End-to-end API tests
ml/                      Crop Guard model: data prep, training, ONNX service (see ml/README.md)
web/                     Next.js 15 PWA with MapLibre
  src/app/(app)/         Map home, market, profile, farmers, reviews, fertilizer, ledger, broadcast, incentives
  src/components/        FarmMap, MapStage, FieldSheet, role homes
docker-compose.yml       vision, db (Postgres 17), api, queue, scheduler, web
```

The browser never sees the Atlas key: map tiles load through `/api/map/tiles/...`, which requires sign-in.

The earlier prototype has been removed; its plan is kept in `docs/archive/`. `docs/DEMO_SCRIPT.md` is the 4-minute demo.

## Tests

```bash
(cd backend && php artisan test)
(cd web && npm test)                    # unit tests: units, photo quality, land geometry, API client
(cd ml && python -m pytest -q tests)    # model service, see ml/README.md
```

CI runs the backend tests on Postgres, plus `composer audit`, `npm audit` and `pip-audit`.
