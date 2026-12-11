#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
archive="${RELEASE_ARCHIVE:?Zadejte cestu k samostatně připravenému lokálnímu testovacímu archivu}"
[[ -f "$archive" ]] || { printf '%s\n' 'Nejdříve vytvořte produkční artefakt.' >&2; exit 1; }
test="$(mktemp -d "$PWD/.artifacts/deploy-test-XXXXXX")"
tar -xzf "$archive" -C "$test"
export DEPLOY_TEST_WEB="$test/web"
compose=(docker compose -p allimedia-deployment-tests -f compose.deployment-test.yaml)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then "${compose[@]}" logs --tail 20 app nginx || true; fi
    "${compose[@]}" down --remove-orphans
    rm -rf "$test"
}
trap cleanup EXIT
docker compose exec -T -e DEPLOY_TEST_WEB="/var/www/html/.artifacts/$(basename "$test")/web" app php tests/Integration/Deployment/prepare.php
"${compose[@]}" config --quiet
"${compose[@]}" up -d --wait --wait-timeout 45 app nginx
"${compose[@]}" run --rm --no-deps driver
