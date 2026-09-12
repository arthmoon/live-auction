.DEFAULT_GOAL := help
SHELL := /bin/bash

PHP      := php
COMPOSER := composer
RR       := ./bin/rr

## —— Setup ——————————————————————————————————————————————————————————

.PHONY: check-env
check-env: ## Verify the host toolchain before anything else fails confusingly
	@$(PHP) -r 'if (PHP_VERSION_ID < 80400) { fwrite(STDERR, sprintf("PHP %s found, 8.4+ required.\n  brew install php@8.4 && brew link --overwrite --force php@8.4\n  (or run the app in Docker: make up-app)\n", PHP_VERSION)); exit(1); } printf("php %s ok\n", PHP_VERSION);'
	@command -v $(COMPOSER) >/dev/null || { echo "composer not found"; exit 1; }
	@docker info >/dev/null 2>&1 || { echo "docker is not running"; exit 1; }
	@$(PHP) -r 'foreach (["pdo_pgsql"] as $$e) { if (!extension_loaded($$e)) { fwrite(STDERR, "missing required extension: $$e\n"); exit(1); } } echo "extensions ok\n";'
	@$(PHP) -r 'foreach (["redis" => "faster cache and locks (predis is used otherwise)", "amqp" => "only needed when the async transport moves to RabbitMQ"] as $$e => $$why) { if (!extension_loaded($$e)) { echo "optional extension $$e missing — $$why\n"; } }'

.PHONY: init
init: check-env ## First run: install deps, fetch the RoadRunner binary, start infra, migrate
	$(COMPOSER) install
	$(PHP) vendor/bin/rr get-binary --location ./bin
	chmod +x $(RR)
	$(MAKE) up
	$(MAKE) db

.PHONY: up
up: ## Start infrastructure (Postgres, Redis, RabbitMQ, Centrifugo, Mailpit)
	docker compose up -d --wait

.PHONY: down
down: ## Stop infrastructure
	docker compose down

.PHONY: fresh
fresh: ## Destroy everything and rebuild from scratch — the check that matters
	docker compose down -v --remove-orphans
	$(MAKE) up
	$(MAKE) db

.PHONY: up-app
up-app: ## Run the app in a container too — no PHP needed on the host
	docker compose -f compose.yaml -f compose.app.yaml up -d --build --wait

.PHONY: logs
logs: ## Tail infrastructure logs
	docker compose logs -f

## —— Run ————————————————————————————————————————————————————————————

.PHONY: serve
serve: ## Run the app under RoadRunner in dev mode (1 worker, recreated per request)
	$(RR) serve -c .rr.dev.yaml

.PHONY: serve-prod
serve-prod: ## Run under the production RoadRunner config (pool of workers, supervisor)
	$(RR) serve -c .rr.yaml

.PHONY: worker
worker: ## Consume the async transport
	$(PHP) bin/console messenger:consume async -vv --time-limit=3600 --memory-limit=256M

.PHONY: rr-status
rr-status: ## RoadRunner health, workers and Prometheus metrics endpoints
	@echo "health : http://127.0.0.1:2114/health"
	@echo "metrics: http://127.0.0.1:2112/metrics"
	@$(RR) workers -i || true

## —— Database ———————————————————————————————————————————————————————

.PHONY: db
db: ## Run migrations on dev and test databases
	$(PHP) bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
	$(PHP) bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test

## —— Quality ————————————————————————————————————————————————————————

.PHONY: qa
qa: cs stan deptrac test ## Everything CI runs, locally

.PHONY: stan
stan: ## Static analysis (PHPStan level 10 + custom domain rules)
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G

.PHONY: deptrac
deptrac: ## Enforce layer and bounded-context boundaries
	$(PHP) vendor/bin/deptrac analyse --config-file=deptrac-layers.yaml --no-progress
	$(PHP) vendor/bin/deptrac analyse --config-file=deptrac-contexts.yaml --no-progress

.PHONY: cs
cs: ## Check code style
	$(PHP) vendor/bin/php-cs-fixer check --diff

.PHONY: cs-fix
cs-fix: ## Fix code style
	$(PHP) vendor/bin/php-cs-fixer fix

.PHONY: rector
rector: ## Preview automated refactorings
	$(PHP) vendor/bin/rector process --dry-run

.PHONY: rector-fix
rector-fix: ## Apply automated refactorings
	$(PHP) vendor/bin/rector process

.PHONY: test
test: ## Run all tests
	$(PHP) vendor/bin/phpunit

.PHONY: test-unit
test-unit: ## Run domain tests only (no container, no I/O — must stay fast)
	$(PHP) vendor/bin/phpunit --testsuite=Unit

.PHONY: test-integration
test-integration: ## Run integration tests (needs `make up`)
	$(PHP) vendor/bin/phpunit --testsuite=Integration

.PHONY: infection
infection: ## Mutation testing over the domain
	$(PHP) vendor/bin/infection --threads=max --show-mutations

## —— Help ———————————————————————————————————————————————————————————

.PHONY: help
help:
	@grep -E '(^[a-zA-Z_-]+:.*?## .*$$)|(^##)' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-18s\033[0m %s\n", $$1, $$2}' \
		| sed -e 's/\[32m##/\n[33m/' -e 's/##//'
