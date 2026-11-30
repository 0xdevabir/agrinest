#!/usr/bin/env bash
# Restores AgriNest from ops/backup.sh output.
#
#   ops/restore.sh --drill <db-*.dump>
#       Safe rehearsal: restores into a throwaway database (agrinest_drill) inside the
#       db container, prints row counts, then drops it. Production data is untouched.
#
#   ops/restore.sh <db-*.dump|predeploy-*.dump> [files-*.tar.gz] [--yes]
#       REAL restore. Takes a safety backup first, stops api/queue/scheduler/web,
#       replaces the agrinest database (and uploads, if a tarball is given), starts
#       everything and waits for /api/health.
#
# Only uses `docker compose -p agrinest`; never touches other projects.
set -Eeuo pipefail

# shellcheck source=ops/lib.sh
source "$(dirname "$0")/lib.sh"
OPS_DIR="$(cd "$(dirname "$0")" && pwd)"

usage() { sed -n '2,14p' "$0"; exit 2; }

drill=false yes=false args=()
for a in "$@"; do
  case "$a" in
    --drill) drill=true ;;
    --yes) yes=true ;;
    -h|--help) usage ;;
    *) args+=("$a") ;;
  esac
done
[ "${#args[@]}" -ge 1 ] || usage
db_dump="$(realpath "${args[0]}")"
files_tar="${args[1]:+$(realpath "${args[1]}")}"
[ -f "$db_dump" ] || die "no such dump: $db_dump"
[ -z "$files_tar" ] || [ -f "$files_tar" ] || die "no such archive: $files_tar"

cd "$APP_DIR" || die "$APP_DIR not found"

if $drill; then
  log "DRILL: restoring $db_dump into throwaway database agrinest_drill"
  compose exec -T db dropdb -U agrinest --if-exists agrinest_drill
  compose exec -T db createdb -U agrinest agrinest_drill
  trap 'compose exec -T db dropdb -U agrinest --if-exists agrinest_drill || true' EXIT
  compose exec -T db pg_restore -U agrinest -d agrinest_drill --no-owner --exit-on-error < "$db_dump"
  log "row counts in the restored copy:"
  compose exec -T db psql -U agrinest -d agrinest_drill -v ON_ERROR_STOP=1 -c \
    "select 'users' t, count(*) from users union all select 'fields', count(*) from fields
     union all select 'scans', count(*) from scans union all select 'audit_logs', count(*) from audit_logs
     union all select 'migrations', count(*) from migrations;"
  if [ -n "$files_tar" ]; then
    log "checking files archive"
    tar tzf "$files_tar" > /dev/null && log "files archive OK ($(tar tzf "$files_tar" | wc -l) entries)"
  fi
  log "DRILL passed. agrinest_drill will be dropped."
  exit 0
fi

if ! $yes; then
  printf 'This REPLACES the production agrinest database%s with:\n  %s\n%s\nType "restore agrinest" to continue: ' \
    "${files_tar:+ and uploads}" "$db_dump" "${files_tar:+  $files_tar}"
  read -r answer
  [ "$answer" = "restore agrinest" ] || die "aborted"
fi

log "safety backup of the current state first"
"$OPS_DIR/backup.sh"

log "stopping app containers (db stays up)"
compose stop web api queue scheduler

log "restoring database"
compose exec -T db pg_restore -U agrinest -d agrinest --clean --if-exists --no-owner --single-transaction --exit-on-error < "$db_dump"

if [ -n "$files_tar" ]; then
  log "restoring uploads"
  compose run --rm --no-deps -T --entrypoint sh api -c \
    'cd /app/storage/app && rm -rf public/* private/* && tar xzf -' < "$files_tar"
fi

log "starting app containers"
compose up -d
wait_healthy 240 || die "restored, but the app is not healthy; check: docker compose -p agrinest logs api"
log "restore complete"
