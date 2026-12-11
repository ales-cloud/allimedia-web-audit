DC = docker compose

.PHONY: init up down build migrate test lint format analyse ui verify check dev owner logs test-crawler test-audit test-reports test-browser test-browser-live test-browser-queue test-pdf test-deployment update-psl

.NOTPARALLEL: check ui

init:
	bash scripts/dev-init.sh

up:
	$(DC) up -d --build --wait

down:
	$(DC) down

build:
	$(DC) run --rm --no-deps node npm run build

migrate:
	$(DC) exec -T app php artisan migrate --no-interaction

test:
	$(DC) exec -T app php artisan test

test-crawler:
	bash scripts/test-crawler.sh

test-audit:
	bash scripts/test-audit.sh

test-reports:
	bash scripts/test-reports.sh

test-browser:
	bash scripts/test-browser.sh

test-browser-live:
	bash scripts/test-browser-live.sh

test-browser-queue:
	bash scripts/test-browser-queue.sh

test-pdf:
	bash scripts/test-pdf.sh

test-deployment:
	bash scripts/test-deployment.sh

update-psl:
	$(DC) run --rm --no-deps --entrypoint php composer scripts/update-psl.php

lint:
	$(DC) exec -T app vendor/bin/pint --test

format:
	$(DC) exec -T app vendor/bin/pint

analyse:
	$(DC) exec -T app vendor/bin/phpstan analyse --memory-limit=512M

ui: test-audit test-browser test-browser-live test-browser-queue
	$(DC) run --rm --no-deps ui-tests

verify:
	$(DC) config --quiet
	$(DC) exec -T app php artisan app:check-infrastructure
	$(DC) exec -T app php artisan app:scheduler-health

check: test lint analyse build test-crawler ui test-reports verify

dev:
	$(DC) run --rm --no-deps node

owner:
	$(DC) exec app php artisan app:create-owner

logs:
	$(DC) logs --tail=100
