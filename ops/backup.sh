#!/usr/bin/env bash
# Nightly backup: Postgres dump + uploaded files, kept for 14 days.
#
#   ops/backup.sh
#
# Writes to /opt/webnest/agrinest/backups (mode 0700, files 0600):
#   db-<UTC timestamp>.dump        pg_dump custom format (restore with ops/restore.sh)
#   files-<UTC timestamp>.tar.gz   /app/storage/app/{public,private} from the api container
# Deletes db-*, files-* and predeploy-* older than RETENTION_DAYS (default 14).
# Only uses `docker compose -p agrinest`; never touches other projects.
set -Eeuo pipefail

# shellcheck source=ops/lib.sh
source "$(dirname "$0")/lib.sh"
RETENTION_DAYS="${RETENTION_DAYS:-14}"

cd "$APP_DIR" || die "$APP_DIR not found"
umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

ts="$(date -u +%Y%m%dT%H%M%SZ)"
db="$BACKUP_DIR/db-$ts.dump"
files="$BACKUP_DIR/files-$ts.tar.gz"
trap 'rm -f "$db.partial" "$files.partial"' EXIT

log "dumping database -> $db"
compose exec -T db pg_dump -U agrinest -d agrinest --format=custom > "$db.partial"
# Prove the dump is readable before we call it a backup.
compose exec -T db pg_restore --list < "$db.partial" > /dev/null || die "dump failed verification"
mv "$db.partial" "$db"

log "archiving uploads -> $files"
# shellcheck disable=SC2016 # expanded inside the container
compose exec -T api sh -c 'cd /app/storage/app && tar czf - $(ls -d public private 2>/dev/null)' > "$files.partial"
gzip -t "$files.partial" || die "files archive is corrupt"
mv "$files.partial" "$files"

log "db $(du -h "$db" | cut -f1), files $(du -h "$files" | cut -f1)"

log "removing backups older than $RETENTION_DAYS days"
find "$BACKUP_DIR" -maxdepth 1 -type f \( -name 'db-*.dump' -o -name 'files-*.tar.gz' -o -name 'predeploy-*.dump' \) \
  -mtime +"$RETENTION_DAYS" -print -delete

log "backup complete"
