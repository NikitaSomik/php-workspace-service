.DEFAULT_GOAL := help
.PHONY: help bash build up down logs cache-clear migrate \
        db-create db-drop db-wipe db-reset db-seed db-fresh db-dump db-restore \
        run-phpstan run-deptrac run-cs fix-cs run-tests mutation coverage audit lint-container validate-schema \
        verify-fast verify fix-and-verify \
        generate-openapi queue-stats queue-failed restart-worker

EXEC = docker compose exec app

## —— Docker ——————————————————————————————————————
bash:           ## Connect to PHP container
	$(EXEC) bash

build:          ## Rebuild Docker images
	docker compose build

up:             ## Start containers
	docker compose up -d

down:           ## Stop containers
	docker compose down

logs:           ## View container logs
	docker compose logs -f

## —— Symfony ——————————————————————————————————————
cache-clear:    ## Clear Symfony cache
	$(EXEC) php bin/console cache:clear

migrate:        ## Run database migrations
	$(EXEC) php bin/console doctrine:migrations:migrate --no-interaction

## —— Database —————————————————————————————————————
db-create:      ## Create database
	$(EXEC) php bin/console doctrine:database:create --if-not-exists

db-drop:        ## Drop database
	$(EXEC) php bin/console doctrine:database:drop --force --if-exists

db-wipe:        ## Drop all tables (keeps database)
	$(EXEC) php bin/console doctrine:schema:drop --force --full-database

db-reset:       ## Wipe + migrate
db-reset: db-wipe migrate

db-seed:        ## Load fixtures (10k users + tasks)
	$(EXEC) php -d memory_limit=512M bin/console foundry:load-fixtures --append --no-debug --no-interaction

db-fresh:       ## Reset + seed (clean DB with test data)
db-fresh: db-reset db-seed

db-dump:        ## Save DB dump (name=mybackup)
	docker compose exec db pg_dump -U workspace -Fc workspace > $(or $(name),dump).dump
	@echo "Dump saved: $(or $(name),dump).dump"

db-restore:     ## Restore from dump (name=mybackup)
	docker compose exec -T db pg_restore -U workspace -d workspace --clean --if-exists < $(or $(name),dump).dump
	@echo "Database restored from $(or $(name),dump).dump"

## —— Queue ———————————————————————————————————————
queue-stats:    ## Count the messages waiting in each transport
	$(EXEC) php bin/console messenger:stats

queue-failed:   ## List the messages that failed for good
	$(EXEC) php bin/console messenger:failed:show

restart-worker: ## Restart the worker and the relay: they keep the code they started with
	docker compose restart worker worker-outbox

## —— Code Quality —————————————————————————————————
run-phpstan:    ## Run PHPStan static analysis
	$(EXEC) vendor/bin/phpstan analyse

run-deptrac:    ## Check the dependencies between modules
	$(EXEC) vendor/bin/deptrac analyse --no-progress

run-cs:         ## Check code style
	$(EXEC) vendor/bin/php-cs-fixer fix --dry-run --diff

fix-cs:         ## Fix code style
	$(EXEC) vendor/bin/php-cs-fixer fix

run-tests:      ## Run tests
	$(EXEC) vendor/bin/phpunit

mutation:       ## Mutation testing of the lines changed against origin/main (ADR 0051)
	$(EXEC) vendor/bin/infection --git-diff-lines --git-diff-base=origin/main --with-uncovered --threads=max --show-mutations=max --log-verbosity=all --no-progress

coverage:       ## Generate coverage report
	$(EXEC) env XDEBUG_MODE=coverage vendor/bin/phpunit --coverage-html var/coverage
	@echo "Coverage report: var/coverage/index.html"

audit:          ## Check the locked dependencies against known security advisories
	$(EXEC) composer audit --locked --no-interaction

lint-container: ## Check the service definitions of the dev and prod containers
	$(EXEC) php bin/console lint:container
	$(EXEC) php bin/console lint:container --env=prod

validate-schema: ## Rebuild the test database from this branch's migrations, then check it matches the mapping
	$(EXEC) php bin/console doctrine:database:drop --env=test --force --if-exists
	$(EXEC) php bin/console doctrine:database:create --env=test
	$(EXEC) php bin/console doctrine:migrations:migrate --no-interaction --env=test
	$(EXEC) php bin/console doctrine:schema:validate --env=test

verify-fast:    ## Quick checks of what the branch changed
	$(EXEC) bin/verify-fast

verify:         ## Run everything CI runs
verify: audit run-cs lint-container run-phpstan run-deptrac validate-schema run-tests mutation

fix-and-verify: ## Fix cs, then everything else CI runs
fix-and-verify: audit fix-cs lint-container run-phpstan run-deptrac validate-schema run-tests mutation

## —— Docs —————————————————————————————————————————
generate-openapi: ## Generate OpenAPI spec
	$(EXEC) php bin/console nelmio:apidoc:dump --format=json > docs/openapi.json
	@echo "OpenAPI spec: docs/openapi.json"

## —— Help —————————————————————————————————————————
help:           ## Show this help
	@grep -E '(^[a-zA-Z_-]+:.*##|^## ——)' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*##"}; /^## ——/{print "\n" $$0; next} {printf "  \033[36m%-20s\033[0m %s\n", $$1, $$2}'
