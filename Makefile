.DEFAULT_GOAL := help
SHELL := /bin/bash

DC   := docker compose
# Static analysis needs nothing but the code: a throwaway container, no services,
# works with the stack down.
RUN  := $(DC) run --rm --no-deps -T app
# Needs Postgres and friends, but not a running app container — `run` starts the
# dependencies itself. This is the default for anything that touches data.
RUND := $(DC) run --rm -T app
# Needs the app container actually serving HTTP. Only the worker test does.
EXEC := $(DC) exec -T app

## —— Setup ——————————————————————————————————————————————————————————

.PHONY: check-env
check-env: ## Verify the host has what it needs — which is only Docker
	@docker info >/dev/null 2>&1 || { echo "Docker is not running. That is the only host requirement."; exit 1; }
	@$(DC) version >/dev/null 2>&1 || { echo "docker compose v2 is required."; exit 1; }
	@echo "docker ok — no host PHP needed"

.PHONY: init
# Migrate, then start — in that order. It used to be the other way round and
# nothing minded, because the only process started was a web server that does
# not touch the database until asked. The workers do: a relay that comes up
# before its table exists crashes, restarts and crashes again, and `up --wait`
# reports a stack that never became healthy. `make db` brings Postgres up by
# itself, so nothing is lost by going first.
init: check-env ## First run: build the image, install deps, migrate, start everything
	$(DC) build
	$(DC) run --rm --no-deps app composer install
	$(DC) run --rm --no-deps app php bin/console lexik:jwt:generate-keypair --skip-if-exists
	$(MAKE) db
	$(MAKE) up

.PHONY: up
# The timeout is what turns a crash loop into a failure. A service that keeps
# restarting never becomes healthy and never quite exits either, so without a
# limit `--wait` waits for it for as long as the job is allowed to run.
up: ## Start everything, including the app
	$(DC) up -d --wait --wait-timeout 180

.PHONY: down
down: ## Stop everything
	$(DC) down

.PHONY: fresh
fresh: ## Destroy everything and rebuild from scratch — the check that matters
	$(DC) down -v --remove-orphans
	$(DC) build --no-cache
	$(DC) run --rm --no-deps app composer install
	$(DC) run --rm --no-deps app php bin/console lexik:jwt:generate-keypair --skip-if-exists
	$(MAKE) db
	$(MAKE) up

.PHONY: logs
logs: ## Tail application logs
	$(DC) logs -f app

.PHONY: sh
sh: ## Shell inside the app container
	$(DC) exec app sh

## —— Run ————————————————————————————————————————————————————————————

.PHONY: restart
restart: ## Restart the app and both workers (needed after changing .rr.yaml, config/, or code a worker runs)
	$(DC) restart app worker outbox-relay

.PHONY: serve-prod
serve-prod: ## Run the production RoadRunner config — a real worker pool, supervised
	$(DC) exec app rr serve -c .rr.yaml

.PHONY: worker
worker: ## Consume the async transport and run the scheduler, verbosely (the compose service does the same, quietly)
	$(RUND) php bin/console messenger:consume async scheduler_default -vv --time-limit=3600 --memory-limit=256M

.PHONY: workers
workers: ## What the RoadRunner pool is doing right now
	@echo "health : http://127.0.0.1:2114/health"
	@echo "metrics: http://127.0.0.1:2112/metrics"
	@$(DC) exec app rr workers -i || true

.PHONY: console
console: ## Run a Symfony command: make console c="debug:router"
	$(RUND) php bin/console $(c)

.PHONY: composer
composer: ## Run composer: make composer c="require foo/bar"
	$(RUND) composer $(c)

## —— Database ———————————————————————————————————————————————————————

.PHONY: db
db: ## Run migrations and create transport tables, on dev and test databases
	@if ls migrations/Version*.php >/dev/null 2>&1; then \
		$(RUND) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration; \
		$(RUND) php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test; \
	else \
		echo "no migrations yet — the first one arrives with the Auction context"; \
	fi
	$(RUND) php bin/console messenger:setup-transports

.PHONY: migration
migration: ## Generate a migration from the gap between the mapping and the database
	$(RUND) php bin/console doctrine:migrations:diff --no-interaction

# Three times now a local database has drifted from the migrations while CI
# started clean, so there is a cheap way back to the runner's conditions.
# `fresh` also rebuilds the images without cache, which is minutes for a
# problem that is seconds.
.PHONY: db-reset
db-reset: ## Drop both databases and build them again from the migrations
	$(RUND) php bin/console doctrine:schema:drop --full-database --force
	$(RUND) php bin/console doctrine:schema:drop --full-database --force --env=test
	$(MAKE) db

.PHONY: db-validate
db-validate: ## Assert the database matches the mapping — no silent schema drift
	$(RUND) php bin/console doctrine:schema:validate

.PHONY: psql
psql: ## Open a psql shell
	$(DC) exec postgres psql -U auction -d auction

## —— Quality ————————————————————————————————————————————————————————

.PHONY: qa
# Everything CI runs, in the same order — with one difference that is stated
# rather than hidden: mutation testing covers only what changed (see below).
qa: cs stan deptrac rector db-validate test infection ## Everything CI runs, locally — same steps, same order; mutations on the diff only

.PHONY: stan
stan: ## Static analysis (PHPStan level 10 + custom domain rules)
	$(RUN) vendor/bin/phpstan analyse --memory-limit=1G

# Deptrac prints "Syntax Error" for a file it cannot parse and then exits 0.
# A file it cannot read is a file it does not check, so the gate goes quiet
# while the build stays green. Turn that silence into a failure.
define deptrac_analyse
	@out="$$($(RUN) vendor/bin/deptrac analyse --config-file=$(1) --no-progress 2>&1)"; status=$$?; \
	printf '%s\n' "$$out"; \
	if printf '%s\n' "$$out" | grep -q 'Syntax Error'; then \
		printf '\n%s\n' 'deptrac could not parse the file(s) above, so it did not check them: $(1) proved nothing.' >&2; \
		exit 1; \
	fi; \
	exit $$status
endef

.PHONY: deptrac
deptrac: ## Enforce layer and bounded-context boundaries
	$(call deptrac_analyse,deptrac-layers.yaml)
	$(call deptrac_analyse,deptrac-contexts.yaml)

.PHONY: cs
cs: ## Check code style
	$(RUN) vendor/bin/php-cs-fixer check --diff

.PHONY: cs-fix
cs-fix: ## Fix code style
	$(RUN) vendor/bin/php-cs-fixer fix

# Everything the tools can repair without a decision from anyone. Run this
# before qa: a round trip spent on an unused import is a round trip wasted,
# and qa deliberately runs the *checking* forms so that it still mirrors CI.
#
# Rector first, style second, and not the other way round. Rector rewrites
# code and leaves the result in whatever shape its printer produces — a new
# import lands at the top of the list rather than in order — so the style pass
# has to be the one that runs last.
.PHONY: fix
fix: rector-fix cs-fix ## Apply every automatic fix (Rector, then style)

.PHONY: rector
rector: ## Preview automated refactorings
	$(RUN) vendor/bin/rector process --dry-run

.PHONY: rector-fix
rector-fix: ## Apply automated refactorings
	$(RUN) vendor/bin/rector process

.PHONY: test
test: ## Run all tests
	$(RUND) vendor/bin/phpunit

.PHONY: test-unit
test-unit: ## Domain tests only — no container, no I/O, must stay fast
	$(RUN) vendor/bin/phpunit --testsuite=Unit

.PHONY: test-integration
test-integration: ## Integration tests (needs the stack up)
	$(RUND) vendor/bin/phpunit --testsuite=Integration

.PHONY: test-worker
test-worker: ## Hammer one RoadRunner worker and assert it does not leak (needs `make up`)
	@$(DC) ps --services --filter status=running | grep -qx app || { echo "the app container must be serving HTTP for this test — run 'make up' first"; exit 1; }
	$(EXEC) env RR_BASE_URL=http://127.0.0.1:8080 vendor/bin/phpunit --testsuite=Integration --group=roadrunner

.PHONY: infection
# Two runs, on purpose.
#
# Locally, only the lines changed since origin/main are mutated. A full run
# here took forty seconds in December and over five minutes by the 21st, with
# a hundred mutants timing out whenever the development stack was up — on a
# suite whose unit tests finish in one second. The cause was not found; the
# runtime of a check that nobody waits for is the runtime of a check that
# stops being run.
#
# CI runs everything, on a machine with nothing else on it, and CI is the gate.
# What the local run cannot see is a test weakened for code that did not
# change — and that code was verified by CI on the commit before, and is again.
#
# Both runs fail on a timeout, which Infection itself counts as a kill: see
# tools/bin/infection-no-timeouts.
infection: ## Mutation testing over what changed since origin/main (the full run is CI's, or `make infection-full`)
	$(RUN) tools/bin/infection-changed

.PHONY: infection-full
infection-full: ## Mutation testing over the whole domain, as CI runs it
	$(RUN) sh -c 'rm -f var/infection-summary.log && vendor/bin/infection --threads=max --show-mutations && tools/bin/infection-no-timeouts'

## —— Help ———————————————————————————————————————————————————————————

.PHONY: help
help:
	@grep -E '(^[a-zA-Z_-]+:.*?## .*$$)|(^##)' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "\033[32m%-18s\033[0m %s\n", $$1, $$2}' \
		| sed -e 's/\[32m##/\n[33m/' -e 's/##//'
