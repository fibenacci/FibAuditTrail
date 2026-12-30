.DEFAULT_GOAL := help
RUN := docker compose run --rm php
CS_FIXER := $(RUN) php-cs-fixer fix --config=.php-cs-fixer.dist.php --allow-risky=yes

.PHONY: help build install shell phpstan phpmd cs-check cs-fix test test-integration test-admin test-e2e lint-admin validate lint shop-up shop-install shop-admin shop-down

help: ## List the targets
	@grep -E '^[a-z-]+:.*##' $(MAKEFILE_LIST) | awk -F ':.*## ' '{printf "%-18s %s\n", $$1, $$2}'

build: ## Build the PHP image
	docker compose build php

install: ## Install Shopware and the dev tools, another version with SHOPWARE_VERSION='~6.7.0'
	$(RUN) install-shopware

shell: ## Open a shell in the PHP container
	$(RUN) bash

phpstan: ## Run PHPStan
	$(RUN) phpstan analyse -c phpstan.dist.neon --memory-limit=1G

phpmd: ## Run PHPMD
	$(RUN) phpmd src text phpmd.xml.dist

cs-check: ## Check the code style without changing files
	$(CS_FIXER) --dry-run --diff

cs-fix: ## Fix the code style
	$(CS_FIXER)

test: ## Run the unit tests
	$(RUN) phpunit --testsuite unit

test-integration: ## Run the integration tests in a fresh test database
	docker compose up -d --wait mariadb
	$(RUN) phpunit --testsuite integration

test-admin: ## Run the administration tests
	docker compose --profile tools run --rm node node --test "tests/Administration/*.test.mjs"

# The dev tools are installed to /node_modules, where Node looks last: the node service mounts the sources
# read-only. Their package.json lives in tests/, as Shopware 6.7 installs one in the plugin's root with every build.
lint-admin: ## Lint the administration sources and their tests
	docker compose --profile tools run --rm node sh -c 'cp tests/package.json tests/package-lock.json / && npm ci --prefix / --no-audit --no-fund --loglevel=error && /node_modules/.bin/eslint .'

validate: ## Check composer.json, the workflows, the Dockerfile, the install script and the compose file
	docker run --rm -v "$(CURDIR):/app:ro" -w /app composer:2.11.4 validate --strict --no-check-version
	docker run --rm -v "$(CURDIR):/repo:ro" -w /repo rhysd/actionlint:1.7.12 -color
	docker run --rm -i hadolint/hadolint:v2.12.0 < .docker/Dockerfile
	docker run --rm -v "$(CURDIR):/mnt:ro" koalaman/shellcheck:v0.10.0 .docker/install-shopware.sh
	docker compose --profile tools --profile shop config --quiet

lint: cs-check phpstan phpmd ## Run every static PHP check

SHOP_SERVICE ?= shopware
SHOP := docker compose --profile shop exec -T $(SHOP_SERVICE)

shop-up: ## Start a local Shopware with the plugin mounted (http://localhost:8892/admin, admin / shopware)
	docker compose --profile shop up -d --wait $(SHOP_SERVICE)

shop-install: ## Install and activate the plugin in the local Shopware, then build the administration
	$(SHOP) bin/console plugin:refresh
	$(SHOP) bin/console plugin:install --activate --clearCache FibAuditTrail
	$(MAKE) shop-admin

# Extensions only: the image ships the core administration, and a full build that runs out of memory leaves it empty.
shop-admin: ## Rebuild the plugin's administration in the local Shopware after a change
	docker compose --profile shop exec -T -e SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1 -e SHOPWARE_ADMIN_SKIP_SOURCEMAP_GENERATION=1 $(SHOP_SERVICE) bash -c './bin/build-administration.sh'
	$(SHOP) bin/console cache:clear

test-e2e: ## Run the browser tests against the local Shopware, after shop-up and shop-install
	docker compose --profile shop --profile tools run --rm -e CI -e SHOP_URL=http://$(SHOP_SERVICE) playwright sh -c 'cp tests/package.json tests/package-lock.json / && npm ci --prefix / --no-audit --no-fund --loglevel=error && /node_modules/.bin/playwright test'

shop-down: ## Stop the local Shopware and drop its data
	docker compose --profile shop rm -sfv $(SHOP_SERVICE)
