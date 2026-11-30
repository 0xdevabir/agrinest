# shellcheck shell=bash
# Shared helpers for the ops scripts. Sourced, not executed.
# Everything is scoped to the "agrinest" compose project. These scripts must never
# touch other projects on the shared server (no global prune, no other stacks).

APP_DIR="${APP_DIR:-/opt/webnest/agrinest}"
PROJECT="agrinest"
BACKUP_DIR="${BACKUP_DIR:-$APP_DIR/backups}"

log() { printf '[%s] %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*"; }
die() { log "ERROR: $*" >&2; exit 1; }

# Callers cd to $APP_DIR first so compose picks up docker-compose.yml and .env there.
compose() { docker compose -p "$PROJECT" "$@"; }

# Reads KEY from $APP_DIR/.env (last occurrence, quotes stripped).
env_value() {
  local key="$1" default="${2:-}" value
  value="$(grep -E "^${key}=" "$APP_DIR/.env" 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d "\"'" || true)"
  printf '%s' "${value:-$default}"
}

# Polls the deep health endpoint until it returns 200 or the timeout passes.
wait_healthy() {
  local timeout="${1:-180}" port url deadline
  port="$(env_value API_PORT 8000)"
  url="http://127.0.0.1:${port}/api/health"
  deadline=$(( $(date +%s) + timeout ))
  log "Waiting for $url (up to ${timeout}s)"
  while [ "$(date +%s)" -lt "$deadline" ]; do
    if curl -fsS --max-time 5 "$url" >/dev/null 2>&1; then
      log "Healthy: $(curl -sS --max-time 5 "$url" || true)"
      return 0
    fi
    sleep 5
  done
  log "Not healthy after ${timeout}s. Last response: $(curl -sS --max-time 5 "$url" 2>&1 || true)"
  return 1
}
