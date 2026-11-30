# AgriNest operations

Production runs on a **shared** server at `/opt/webnest/agrinest`, compose project
`agrinest`. Every command here is scoped with `docker compose -p agrinest`. Never run
global Docker commands (`docker system prune`, `docker volume prune`, ...) or touch
other projects or other sites' nginx config.

```
nginx (TLS, agrinest.webnest.app) -> 127.0.0.1:$WEB_PORT  web (Next.js)  --/api-->  api (Laravel/FrankenPHP)
                                      127.0.0.1:$API_PORT  api  <- health checks, k6
                                      queue (queue:work), scheduler (schedule:work), db (Postgres 17, not published)
```

| File | Purpose |
|---|---|
| `deploy.sh` | Server-side deploy with pre-deploy backup, health gate and automatic rollback. Run by `.github/workflows/deploy.yml`. |
| `backup.sh` | Nightly `pg_dump` + uploads tarball into `backups/`, 14-day rotation. |
| `restore.sh` | `--drill` rehearsal into a throwaway database, or a real restore. |
| `lib.sh` | Helpers shared by backup/restore. |
| `k6/smoke.js` | Smoke/load test of login and the hero read endpoints (p95 < 800 ms). |

## One-time server setup

1. `.env` in `/opt/webnest/agrinest` from `.env.example`. Make sure:
   `SEED_DEMO=false`, `DEMO_LOGIN=false`, `API_PORT=8010`, `WEB_PORT=5183`.
2. Ports now bind to `127.0.0.1`. After the first deploy, check from outside the server
   that `http://<server-ip>:8010/api/health` and `:5183` **no longer answer**.
3. The deploy user needs: ownership of `/opt/webnest/agrinest`, membership of the
   `docker` group, `git`, `curl`, `flock` (util-linux). Its `authorized_keys` holds the
   public half of `DEPLOY_SSH_KEY`. Its git remote must be able to `git fetch` (deploy key
   or https).
4. Health monitoring: point an uptime checker at `https://agrinest.webnest.app/api/health`
   (200 = ok or degraded, 503 = down). The body says which check failed; it never
   contains secrets.

## GitHub secrets (repository, Settings -> Secrets and variables -> Actions)

| Secret | Value |
|---|---|
| `DEPLOY_HOST` | server hostname or IP |
| `DEPLOY_USER` | the deploy user from step 3 |
| `DEPLOY_SSH_KEY` | private key, e.g. from `ssh-keygen -t ed25519 -N '' -f agrinest_deploy` |
| `DEPLOY_KNOWN_HOSTS` | recommended: output of `ssh-keyscan -t ed25519 <host>` (otherwise trust-on-first-use) |
| `DEPLOY_PORT` | optional, default 22 |

Deploys run automatically when CI passes on a push to `main`, or by hand from
Actions -> Deploy -> Run workflow (main only). The `production` environment can be given
required reviewers in Settings -> Environments if you want a manual approval gate.

## Deploys

`ops/deploy.sh <sha>` (what the workflow runs over ssh):

1. Takes a lock, refuses if tracked files were edited on the server.
2. Records the current commit in `.deploy/previous_commit`.
3. `pg_dump` to `backups/predeploy-<time>-<commit>.dump`.
4. `git fetch` + `git merge --ff-only <sha>`.
5. `docker compose -p agrinest up -d --build`, `migrate --force`, `queue:restart`.
6. Polls `http://127.0.0.1:$API_PORT/api/health` and the web root for up to 240 s.
7. On any failure: `git reset --keep <previous>`, rebuild, health check, exit 1.

Migrations are **not** rolled back automatically. If a failed release changed the schema
in a way the old code can't read, restore the pre-deploy dump (below).

Manual deploy on the server: `cd /opt/webnest/agrinest && ops/deploy.sh origin/main`.

## Backups

Install the nightly job in the deploy user's crontab (`crontab -e`):

```cron
# AgriNest nightly backup, 02:30 server time; 14-day rotation inside the script
30 2 * * * /opt/webnest/agrinest/ops/backup.sh >> /opt/webnest/agrinest/backups/backup.log 2>&1
```

Output in `/opt/webnest/agrinest/backups` (mode 700):

- `db-<UTC>.dump`: `pg_dump --format=custom`, verified with `pg_restore --list`.
- `files-<UTC>.tar.gz`: `storage/app/public` and `storage/app/private` (photos).
- `predeploy-<UTC>-<commit>.dump`: written by each deploy.

Files older than 14 days are deleted (`RETENTION_DAYS` overrides). Backups live on the same
disk as the data, so copy them off the server regularly (e.g. `rsync` from another host
or an object-storage sync). That is not automated yet.

## Restore drill (do this monthly, and once right after setup)

The drill restores into a throwaway database inside the `agrinest` db container and drops
it again. The live database is not touched.

```bash
cd /opt/webnest/agrinest
ls -lt backups | head                      # pick the latest pair
ops/restore.sh --drill backups/db-<UTC>.dump backups/files-<UTC>.tar.gz
```

Pass criteria: the script prints row counts for users, fields, scans, audit_logs and
migrations that look like production, says `files archive OK`, and ends with
`DRILL passed`. Note the date and the counts in the team log.

## Real restore

```bash
cd /opt/webnest/agrinest
ops/restore.sh backups/db-<UTC>.dump backups/files-<UTC>.tar.gz
# type "restore agrinest" to confirm
```

It first takes a fresh safety backup, stops web/api/queue/scheduler, replaces the database
(`pg_restore --clean --single-transaction`) and the uploads, starts everything and waits for
`/api/health`. Omit the tarball to restore only the database. After a rollback to an older
commit, restore the matching `predeploy-*.dump`.

## Logs and errors

- `docker compose -p agrinest logs -f api queue` shows JSON lines (`LOG_CHANNEL=json`).
  Every line has `extra.request_id` / `context.request_id`, the same value returned to the
  client in the `X-Request-Id` header. Docker rotates logs at 10 MB x 5 files per container.
- Sentry is off until `SENTRY_DSN` (Laravel) and `NEXT_PUBLIC_SENTRY_DSN` (web, baked in at
  build time) are set in `.env`; deploys tag events with the commit as the release.
  The web side uses Next's `instrumentation.ts` / `instrumentation-client.ts` only. We do
  not wrap `next.config.ts` with `withSentryConfig`, so there is no source-map upload and
  browser stack traces are minified.

## Load test

```bash
k6 run ops/k6/smoke.js                                    # local compose, demo farmer
BASE_URL=https://agrinest.webnest.app K6_PHONE=<test account> K6_PASSWORD=<pw> \
  VUS=10 DURATION=1m k6 run ops/k6/smoke.js
```

It logs in once (login is limited to 10/min per IP), then hits `/auth/me`, `/catalog`,
`/fields`, `/guidance`, `/market` and the role's dashboard. It fails if p95 is 800 ms or
more, or if more than 1% of requests fail. Use a dedicated test account in production.
