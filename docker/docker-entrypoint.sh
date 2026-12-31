#!/bin/sh
# The image's entrypoint (docs/deployment.md): waits for the database, and before the web server
# starts brings its schema up to date; then runs the command (the web server, the worker, cron).
set -e

# In a stack of the public image: the secrets made by its first start, the address.
. /usr/local/bin/telaium-env

# The Mercure hub's key, the same in every container: worked out from APP_SECRET, as the application
# does (App\Module\Realtime\Application\RealtimeHub), unless it is given.
if [ -z "${MERCURE_JWT_SECRET:-}" ]; then
	MERCURE_JWT_SECRET=$(php -r 'echo hash_hmac("sha256", "mercure", (string) getenv("APP_SECRET"));')
	export MERCURE_JWT_SECRET
fi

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
		# The permissions a new version adds. Whoever runs the stack from the source does it by hand.
		if [ -f /secrets/env ]; then
			php bin/console workspace:run --all --quiet -- access:sync
		fi
	fi
fi

exec docker-php-entrypoint "$@"
