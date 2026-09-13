.DEFAULT_GOAL := help
SHELL := /bin/bash

DC   := docker compose
# Commands that need the database and friends run inside the live container.
EXEC := $(DC) exec -T app
# Static analysis needs nothing but the code, so it gets a throwaway container
# and works even when the stack is down.
RUN  := $(DC) run --rm --no-deps -T app

## —— Setup ——————————————————————————————————————————————————————————

.PHONY: check-env
check-env: ## Verify the host has what it needs — which is only Docker
	@docker info >/dev/null 2>&1 || { echo "Docker is not running. That is the only host requirement."; exit 1; }
	@$(DC) version >/dev/null 2>&1 || { echo "docker compose v2 is required."; exit 1; }
	@echo "docker ok — no host PHP needed"

.PHONY: init
init: check-env ## First run: build the image, install deps, start everything, migrate
	$(DC) build
	$(DC) run --rm --no-deps app composer install
	$(MAKE) up
	$(MAKE) db

.PHONY: up
up: ## Start everything, including the app
	$(DC) up -d --wait

.PHONY: down
down: ## Stop everything
	$(DC) down

.PHONY: fresh
fresh: ## Destroy everything and rebuild from scratch — the check that matters
	$(DC) down -v --remove-orphans
	$(DC) build --no-cache
	$(DC) run --rm --no-deps app composer install
	$(MAKE) up
	$(MAKE) db

.PHONY: logs
logs: ## Tail application logs
	$(DC) logs -f app

.PHONY: sh
sh: ## Shell inside the app container
	$(DC) exec app sh

## —— Run ————————————————————————————————————————————————————————————

.PHONY: restart
restart: ## Restart the app (needed after changing .rr.yaml or config/)
	$(DC) restart app

.PHONY: serve-prod
serve-prod: ## Run the production RoadRunner config — a real worker pool, supervised
	$(DC) exec app rr serve -c .rr.yaml

.PHONY: worker
worker: ## Consume the async transport
	$(EXEC) php bin/console messenger:consume async -vv --time-limit=3600 --memory-limit=256M

.PHONY: workers
workers: ## What the RoadRunner pool is doing right now
	@echo "health : http://127.0.0.1:2114/health"
	@echo "metrics: http://127.0.0.1:2112/metrics"
	@$(DC) exec app rr workers -i || true

.PHONY: console
console: ## Run a Symfony command: make console c="debug:router"
	$(EXEC) php bin/console $(c)

.PHONY: composer
composer: ## Run composer: make composer c="require foo/bar"
	$(EXEC) composer $(c)

## —— Database ———————————————————————————————————————————————————————

.PHONY: db
db: ## Run migrations and create transport tables, on dev and test databases
	@if ls migrations/Version*.php >/dev/null 2>&1; then \
		$(EXEC) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration; \
		$(EXEC) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test; \
	else \
		echo "no migrations yet — the first one arrives with the Auction context"; \
	fi
	$(EXEC) php bin/console messenger:setup-transports

.PHONY: psql
psql: ## Open a psql shell
	$(DC) exec postgres psql -U auction -d auction

## —— Quality ————————————————————————————————————————————————————————

.PHONY: qa
qa: cs stan deptrac test ## Everything CI runs, locally

.PHONY: stan
stan: ## Static analysis (PHPStan level 10 + custom domain rules)
	$(RUN) vendor/bin/phpstan analyse --memory-limit=1G

.PHONY: deptrac
deptrac: ## Enforce layer and bounded-context boundaries
	$(RUN) vendor/bin/deptrac analyse --config-file=deptrac-layers.yaml --no-progress
	$(RUN) vendor/bin/deptrac analyse --config-file=deptrac-contexts.yaml --no-progress

.PHONY: cs
cs: ## Check code style
	$(RUN) vendor/bin/php-cs-fixer check --diff

.PHONY: cs-fix
cs-fix: ## Fix code style
	$(RUN) vendor/bin/php-cs-fixer fix

.PHONY: rector
rector: ## Preview automated refactorings
	$(RUN) vendor/bin/rector process --dry-run

.PHONY: rector-fix
rector-fix: ## Apply automated refactorings
	$(RUN) vendor/bin/rector process

.PHONY: test
test: ## Run all tests
	$(EXEC) vendor/bin/phpunit

.PHONY: test-unit
test-unit: ## Domain tests only — no container, no I/O, must stay fast
	$(RUN) vendor/bin/phpunit --testsuite=Unit

.PHONY: test-integration
test-integration: ## Integration tests (needs the stack up)
	$(EXEC) vendor/bin/phpunit --testsuite=Integration

.PHONY: test-worker
test-worker: ## Hammer one RoadRunner worker and assert it does not leak
	$(EXEC) env RR_BASE_URL=http://127.0.0.1:8080 vendor/bin/phpunit --testsuite=Integration --group=roadrunner

.PHONY: infection
infection: ## Mutation testing over the domain
	$(RUN) vendor/bin/infection --threads=max --show-mutations

## —— Help ———————————————————————————————————————————————————————————

.PHONY: help
help:
	@grep -E '(^[a-zA-Z_-]+:.*?## .*$$)|(^##)' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-18s\033[0m %s\n", $$1, $$2}' \
		| sed -e 's/\[32m##/\n[33m/' -e 's/##//'
