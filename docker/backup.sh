#!/usr/bin/env bash
#
# Backs up the production stack while it runs: the database and the uploaded files.
#
#   bash docker/backup.sh     (make stack-backup)
#
#   STACK_ENV    the stack's settings (.env.docker.local)
#   BACKUP_DIR   where the backups go (backups/)
#   BACKUP_KEEP  how many of this stack's are kept there, the newest (7)
#
# Each is a directory, <stack>-<UTC date>-<time>, holding app.dump and storage.tgz. It takes that name
# once it is whole and checked, and only then are the oldest deleted: a failed backup costs none.
# Restoring one: docs/deployment.md, "The data".

set -euo pipefail
cd "$(dirname "$0")/.."

STACK_ENV=${STACK_ENV:-.env.docker.local}
BACKUP_DIR=${BACKUP_DIR:-backups}
BACKUP_KEEP=${BACKUP_KEEP:-7}

fail() {
    echo "Backup failed: $*" >&2
    exit 1
}

[[ $BACKUP_KEEP =~ ^[1-9][0-9]{0,3}$ ]] || fail "BACKUP_KEEP is a number of backups, from 1 up: \"$BACKUP_KEEP\" is not."
[ -f "$STACK_ENV" ] || fail "no settings file $STACK_ENV."

stack() {
    APP_ENV_FILE=$STACK_ENV docker compose --env-file "$STACK_ENV" -f compose.yaml -f compose.prod.yaml "$@"
}

database=$(stack ps -q --status running database)
[ -n "$database" ] || fail 'the stack does not run (make stack-up).'
[ -n "$(stack ps -q --status running php)" ] || fail 'the web server does not run (make stack-up).'
name=$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$database")

# The accounts and the records' files: for the owner only.
umask 077
mkdir -p "$BACKUP_DIR"
exec 9> "$BACKUP_DIR/.$name.lock"
flock -n 9 || fail 'another one is running.'

backup=$BACKUP_DIR/$name-$(date -u +%Y%m%d-%H%M%S)
partial=$BACKUP_DIR/.$name.partial
# One left by a backup that was killed.
rm -rf -- "$partial"
trap 'rm -rf -- "$partial"' EXIT
trap 'exit 130' INT TERM
mkdir "$partial"

# The database first: the files its records name are then there already. The variables are the container's.
# shellcheck disable=SC2016
stack exec -T database sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$APP_DB_NAME"' > "$partial/app.dump" < /dev/null \
    || fail 'pg_dump, see above.'
# 1: a file changed while it was read, one uploaded meanwhile. The rest is whole.
stack exec -T php sh -c 'tar czf - -C /app/var/storage . || [ $? -eq 1 ]' > "$partial/storage.tgz" < /dev/null \
    || fail 'the uploaded files, see above.'

stack exec -T database pg_restore --list < "$partial/app.dump" > /dev/null || fail 'the dump cannot be read back.'
tar tzf "$partial/storage.tgz" > /dev/null || fail 'the archive of the files cannot be read back.'

mv -T -- "$partial" "$backup"
echo "Backup in $backup ($(du -sh "$backup" | cut -f1))"

# This stack's only, by the exact form of their names: they sort by date.
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' \
    | { grep -E "^$name-[0-9]{8}-[0-9]{6}\$" || true; } | sort -r | tail -n "+$((BACKUP_KEEP + 1))" \
    | while read -r old; do
        rm -rf -- "${BACKUP_DIR:?}/$old"
        echo "Deleted $old: the newest $BACKUP_KEEP are kept"
    done
