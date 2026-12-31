#!/bin/sh
# Run by the postgres image once, when its volume is empty (compose.prod.yaml, docker/standalone/compose.yaml): the role the
# application connects as, an ordinary one, and its database. Row-level security, the database's
# own check that no workspace reads another's rows, doesn't apply to superusers nor to roles with
# BYPASSRLS (docs/workspaces.md, "Running in production").
set -eu

# The public image's stack gives the password in a file (docker/standalone/compose.yaml).
APP_DB_PASSWORD=${APP_DB_PASSWORD:-$(cat "$APP_DB_PASSWORD_FILE")}

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
	-v app_user="$APP_DB_USER" -v app_password="$APP_DB_PASSWORD" -v app_db="$APP_DB_NAME" <<'SQL'
CREATE ROLE :"app_user" LOGIN PASSWORD :'app_password' NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE;
CREATE DATABASE :"app_db" OWNER :"app_user";
SQL
