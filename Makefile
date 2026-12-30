# The Symfony CLI exposes DATABASE_URL from the running Docker Compose services.
SYMFONY := symfony
CONSOLE := $(SYMFONY) console
PHP     := $(SYMFONY) php

.DEFAULT_GOAL := help
.PHONY: help up down db db-test assets cs cs-fix phpstan deptrac test test-parallel qa stack-up stack-down stack-logs stack-console stack-backup public-image

help: ## List available targets
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  %-14s %s\n", $$1, $$2}'

up: ## Start the database container
	docker compose up -d --wait

down: ## Stop the containers
	docker compose down

# The core schema must exist before the first migration: it holds core.doctrine_migration_versions.
db: ## Create the dev database and run migrations
	$(CONSOLE) doctrine:database:create --if-not-exists
	$(CONSOLE) dbal:run-sql --quiet 'CREATE SCHEMA IF NOT EXISTS core'
	$(CONSOLE) doctrine:migrations:migrate --no-interaction --allow-no-migration

db-test: ## Create the test database and run migrations
	$(CONSOLE) --env=test doctrine:database:create --if-not-exists
	$(CONSOLE) --env=test dbal:run-sql --quiet 'CREATE SCHEMA IF NOT EXISTS core'
	$(CONSOLE) --env=test doctrine:migrations:migrate --no-interaction --allow-no-migration
	$(CONSOLE) --env=test dbal:run-sql --quiet -- "$$(cat tests/default_workspace_schema.sql)"

cs: ## Check coding standard
	$(PHP) vendor/bin/php-cs-fixer fix --dry-run --diff

cs-fix: ## Fix coding standard
	$(PHP) vendor/bin/php-cs-fixer fix

phpstan: ## Static analysis
	$(CONSOLE) cache:warmup --env=test --quiet
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G --no-progress

deptrac: ## Check layer and module boundaries
	$(PHP) vendor/bin/deptrac analyse --config-file=deptrac.layers.yaml --no-progress
	$(PHP) vendor/bin/deptrac analyse --config-file=deptrac.modules.yaml --no-progress

assets: ## Compile the Sass stylesheets (the pages fail to render without them)
	$(CONSOLE) sass:build --quiet

test: up assets ## Run the test suite (starts the services and builds the styles if needed): TESTS=tests/Unit
	. tests/services.sh && $(PHP) bin/phpunit $(TESTS)

test-parallel: up assets ## The same, several files at a time: JOBS=8, TESTS=tests/Unit
	bash tests/parallel.sh $(TESTS)

qa: cs phpstan deptrac test ## Run every quality check

# The production stack in containers (docs/deployment.md): its settings in STACK_ENV, git-ignored.
STACK_ENV ?= .env.docker.local
STACK     := APP_ENV_FILE=$(STACK_ENV) docker compose --env-file $(STACK_ENV) -f compose.yaml -f compose.prod.yaml

stack-up: ## Build the image and start the production stack (settings in STACK_ENV)
	APP_COMMIT=$$(git describe --always --dirty --exclude='*' 2>/dev/null) $(STACK) up -d --build --wait

stack-down: ## Stop the production stack (its volumes are kept)
	$(STACK) down

stack-logs: ## Follow the production stack's logs
	$(STACK) logs -f

stack-console: ## Run a console command in the production stack: make stack-console CMD="workspace:list"
	$(STACK) exec php php bin/console $(CMD)

stack-backup: ## Back up the production stack: BACKUP_DIR=backups, BACKUP_KEEP=7
	STACK_ENV=$(STACK_ENV) bash docker/backup.sh

# The public image (docs/releasing.md, "The public image"), built from a commit, never from the working
# copy: neither uncommitted changes nor local settings can enter it.
PUBLIC_IMAGE ?= ghcr.io/fedale/telaium
RELEASE      ?= v$(shell cat VERSION)

public-image: ## Build the public image of a release, published nowhere: RELEASE=v1.21.0
	PUBLIC_IMAGE=$(PUBLIC_IMAGE) bash docker/standalone/build.sh $(RELEASE)
