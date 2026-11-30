# AgriNest — Agent Router

**Round 2 plan:** [`docs/ROUND2_PLAN.md`](docs/ROUND2_PLAN.md). **Research:** [`docs/research/`](docs/research/).

## Stack

| Part | What it is |
|---|---|
| `backend/` | Laravel 13 API (PHP 8.4, Sanctum, FrankenPHP) |
| `web/` | Next.js 15 PWA with MapLibre |
| Database | Postgres 17 |
| Deployment | Docker Compose |
| `ml/` | The disease classifier and its ONNX inference service |

The earlier prototype (`apps/`, `libs/`, `supabase/`, `hono-try/`) has been removed. The original AgriSathi plan is kept in `docs/archive/`.

## Workstreams

Each workstream has one owner and its own set of files. See plan §3 for the exact file lists.

| WS | Owns | Gate |
|---|---|---|
| WS1 Platform security | Auth, market concurrency, private photos, districts, indexes, login page | Gate A |
| WS2 DevOps | Compose, Dockerfiles, `.github/`, `ops/`, health, backups, observability | Gate A |
| WS3 Crop Guard AI | `ml/`, CropGuard/Nova services, scan jobs | Gate A (model) / Gate B (integration) |
| WS4 Data & reach | DAM prices, Open-Meteo fallback, SMS, consent, NDVI | Gate B |
| WS5 Farmer UX | PWA/offline, compression, TTS, accessibility, prices and consent UI | Gate B |
| WS6 Pitch & demo | Demo seed, script, deck, video | Demo-ready |

## Hard rules (all agents)

1. **One product, one field record.**
   - Every feature reads and writes the shared Farmer → Field → CropCycle/Scan/Guidance/Listing model.
   - Every state change is audited.
2. **Bangla first.**
   - Every UI string goes through `t(bn, en)`.
   - Fonts are Hind Siliguri.
   - Backend errors must be translatable.
3. **The hero flow must never break.** The hero flow is: scan → AI first look → officer verdict → map/dashboard → yield → market. If it is red, stop and fix it first.
4. **Cut order:** NDVI → voice input → offline scan queue → insurer export → game polish. Never cut the hero flow, security or the shared profile.
5. **External calls fail safely.**
   - Every external call needs a timeout, retries, a cached fallback, and a visible "cached" label.
   - Mention the fallbacks in the pitch.
6. **Chemical advice** cites BRRI/DAE and tells the farmer to confirm with their local officer. Never give doses from the AI.
7. **Privacy.**
   - Photos are private and have EXIF data stripped.
   - Phone numbers are visible only to roles that need them.
   - Aggregate views stop at upazila level.
   - Consent is recorded.
8. **Production standard.**
   - Tests run on Postgres in CI.
   - No N+1 queries.
   - No secrets in code or client bundles.
   - Prefer working thin slices over unfinished breadth.
9. **Git.**
   - Agents work in their own worktree or branch and never push or touch the server.
   - The orchestrator merges to `main` after the tests pass, pushes, and deploys.
10. **Shared server.**
    - Production is `/opt/webnest/agrinest`, compose project `agrinest`.
    - The server hosts other apps. Never run commands outside the `agrinest` project (no global `docker system prune`, no nginx changes to other sites).
