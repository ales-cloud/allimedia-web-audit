#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
run() {
    local name="$1"
    shift
    printf 'Spouštím %s\n' "$name"
    if ! "$@" > "storage/logs/${name}-phase7c.log" 2>&1; then
        tail -n 65 "storage/logs/${name}-phase7c.log"
        return 1
    fi
    printf 'OK %s\n' "$name"
}
# Sdílená testovací databáze vyžaduje sekvenční běhy.
run phpunit docker compose exec -T app php artisan test --compact --no-ansi
run pint docker compose exec -T app vendor/bin/pint --test
run phpstan docker compose exec -T app vendor/bin/phpstan analyse --no-progress --memory-limit=512M
run build docker compose run --rm --no-deps node npm run build
run crawler bash scripts/test-crawler.sh
run audit bash scripts/test-audit.sh
run browser bash scripts/test-browser.sh
run browser-live bash scripts/test-browser-live.sh
run browser-queue bash scripts/test-browser-queue.sh
run ui docker compose run --rm --no-deps ui-tests
run reports bash scripts/test-reports.sh
printf 'Úplná regrese fáze 7C prošla.\n'
