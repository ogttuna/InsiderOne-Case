# Developer entry points. Everything runs in Docker; no local PHP or Node is required.

# Containers run as the host user so files they write (vendor/, node_modules/, storage/) stay editable.
export HOST_UID ?= $(shell id -u)
export HOST_GID ?= $(shell id -g)

COMPOSE := docker compose
PHP     := $(COMPOSE) run --rm --no-deps app
NODE    := $(COMPOSE) run --rm --no-deps assets

.DEFAULT_GOAL := help
.PHONY: help up down destroy restart logs shell test lint format analyse check vite

help: ## List available targets
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z_-]+:.*## / {printf "  \033[36m%-10s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

up: ## Build and start the stack in the background (http://localhost:8000)
	$(COMPOSE) up -d --build --wait app queue fake-anthropic

down: ## Stop the stack
	$(COMPOSE) down

destroy: ## Stop the stack and delete the database volume
	$(COMPOSE) down --volumes

restart: ## Restart the web server, queue worker and fake Claude service (picks up code changes)
	$(COMPOSE) restart app queue fake-anthropic

logs: ## Follow logs of all services
	$(COMPOSE) logs -f

shell: ## Open a shell in the app container
	$(COMPOSE) exec app bash

test: node_modules ## Run the test suites: PHPUnit (against PostgreSQL) and Vitest
	$(COMPOSE) up -d --wait db
	$(PHP) composer test
	$(NODE) npm test

lint: node_modules ## Check code style (Pint, ESLint, Prettier)
	$(PHP) vendor/bin/pint --test
	$(NODE) npm run lint
	$(NODE) npm run format:check

format: node_modules ## Fix code style (Pint, ESLint, Prettier)
	$(PHP) vendor/bin/pint
	$(NODE) npm run lint:fix
	$(NODE) npm run format

analyse: node_modules ## Static analysis (Larastan, vue-tsc)
	$(PHP) vendor/bin/phpstan analyse --memory-limit=1G
	$(NODE) npm run typecheck

check: lint analyse test ## Run every quality gate

vite: ## Run the Vite dev server with HMR instead of the static build
	-$(COMPOSE) --profile dev run --rm --service-ports vite
	rm -f public/hot

node_modules: package-lock.json
	$(NODE) npm ci --no-audit --no-fund
	@touch node_modules
