#!/bin/sh
# The image's entrypoint (docs/deployment.md): waits for the database, and before the web server
# starts brings its schema up to date; then runs the command (the web server, the worker, cron).
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ] || [ "$1" = 'supercronic' ]; then
	tries=60
	until php bin/console dbal:run-sql --quiet 'SELECT 1' >/dev/null 2>&1; do
		tries=$((tries - 1))
		if [ "$tries" -le 0 ]; then
			echo 'The database cannot be reached:' >&2
			php bin/console dbal:run-sql --quiet 'SELECT 1' >&2 || true
			exit 1
		fi
		sleep 1
	done

	# Once, by the web server's container: the worker and cron wait for it to be healthy.
	# The core schema must exist before the first migration: it holds core.doctrine_migration_versions.
	if [ "$1" = 'frankenphp' ] && [ "${RUN_MIGRATIONS:-1}" = '1' ]; then
		php bin/console dbal:run-sql --quiet 'CREATE SCHEMA IF NOT EXISTS core'
		php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	fi
fi

exec docker-php-entrypoint "$@"
