#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export REPORTS_TEST_PREFIX="phase4b-e2e-$(date +%s)-$$-"
compose=(docker compose -p allimedia-reports-tests -f compose.reports-test.yaml)
cleanup() {
    status=$?
    "${compose[@]}" run --rm --no-deps seed cleanup || true
    if [[ "$status" -ne 0 ]]; then
        "${compose[@]}" logs --tail 30 queue nginx || true
    fi
    "${compose[@]}" down --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" up -d --wait app queue nginx reports-mailpit
"${compose[@]}" run --rm --no-deps seed setup
"${compose[@]}" run --rm --no-deps ui-tests
"${compose[@]}" run --rm --no-deps seed verify
