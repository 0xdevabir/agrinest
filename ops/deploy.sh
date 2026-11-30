#!/usr/bin/env bash
# Deploys AgriNest ON the production server. Self-contained on purpose: the deploy
# workflow pipes this file over ssh (`bash -s -- <sha>`), so it works even before
# the server's checkout contains ops/.
#
#   ops/deploy.sh [<commit-sha>|origin/main]
#
# Steps: lock -> record current commit -> pre-deploy pg_dump -> fast-forward to the
# target -> build + up -> migrate -> health gate. On any failure after the code
# changed, it resets to the previous commit, rebuilds and exits non-zero.
#
# Scope: only `docker compose -p agrinest` in /opt/webnest/agrinest. Never prunes,
# never touches other compose projects, nginx or system packages.
set -Eeuo pipefail

APP_DIR="${APP_DIR:-/opt/webnest/agrinest}"
PROJECT="agrinest"
TARGET="${1:-origin/main}"
HEALTH_TIMEOUT="${HEALTH_TIMEOUT:-240}"

log() { printf '[%s] deploy: %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }
# stdin is /dev/null: the deploy workflow pipes this script into `bash -s`, and
# `compose exec` would otherwise swallow the rest of the script from stdin.
compose() { docker compose -p "$PROJECT" "$@" </dev/null; }
env_value() {
  local value
  value="$(grep -E "^$1=" .env 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d "\"'" || true)"
  printf '%s' "${value:-${2:-}}"
}

wait_healthy() {
  local url web deadline
  url="http://127.0.0.1:$(env_value API_PORT 8000)/api/health"
  web="http://127.0.0.1:$(env_value WEB_PORT 5173)/"
  deadline=$(( $(date +%s) + HEALTH_TIMEOUT ))
  log "health gate: $url and $web (up to ${HEALTH_TIMEOUT}s)"
  while [ "$(date +%s)" -lt "$deadline" ]; do
    if curl -fsS --max-time 5 "$url" >/dev/null 2>&1 && curl -fsS --max-time 5 -o /dev/null "$web" 2>/dev/null; then
      log "healthy: $(curl -sS --max-time 5 "$url" || true)"
      return 0
    fi
    sleep 5
  done
  log "unhealthy. last api response: $(curl -sS --max-time 5 "$url" 2>&1 || true)"
  return 1
}

cd "$APP_DIR" || die "$APP_DIR not found"
[ -f .env ] || die ".env missing in $APP_DIR"

# One deploy at a time.
mkdir -p .deploy backups
exec 9>.deploy/lock
if command -v flock >/dev/null; then flock -n 9 || die "another deploy is running"; else log "flock not found; running without a deploy lock"; fi

# Refuse to deploy over hand edits to tracked files; they would be lost on rollback.
if ! git diff --quiet || ! git diff --cached --quiet; then die "tracked files have local changes; commit or discard them first"; fi

PREV="$(git rev-parse HEAD)"
echo "$PREV" > .deploy/previous_commit
log "current commit $PREV"

# Pre-deploy database backup (kept with the nightly ones, same 14-day rotation).
if [ -n "$(compose ps -q db 2>/dev/null)" ]; then
  dump="backups/predeploy-$(date -u +%Y%m%dT%H%M%SZ)-${PREV:0:12}.dump"
  log "pre-deploy backup -> $dump"
  (umask 077; compose exec -T db pg_dump -U agrinest -d agrinest --format=custom > "$dump.partial")
  mv "$dump.partial" "$dump"
else
  log "db container not running; skipping pre-deploy backup (first deploy?)"
fi

git fetch --prune origin
git merge --ff-only "$TARGET" || die "cannot fast-forward to $TARGET"
NEW="$(git rev-parse HEAD)"
log "updated to $NEW"

rollback() {
  local code=$?
  trap - ERR
  log "deploy of $NEW FAILED (exit $code); rolling back to $PREV"
  git reset --keep "$PREV" || git reset --hard "$PREV"
  export SENTRY_RELEASE="${PREV:0:12}"
  compose up -d --build || log "rollback rebuild failed; manual action needed"
  # Migrations are not reverted automatically. If the failed release changed the
  # schema incompatibly, restore the pre-deploy dump with ops/restore.sh.
  if wait_healthy; then log "rolled back to $PREV and healthy"; else log "rolled back to $PREV but STILL unhealthy"; fi
  exit 1
}
trap rollback ERR

export SENTRY_RELEASE="${NEW:0:12}"
compose up -d --build
compose exec -T api php artisan migrate --force
# Workers keep old code in memory until restarted; tell them to exit after their current job.
compose exec -T api php artisan queue:restart || true
wait_healthy || false

trap - ERR
echo "$NEW" > .deploy/current_commit
log "deployed $NEW"
