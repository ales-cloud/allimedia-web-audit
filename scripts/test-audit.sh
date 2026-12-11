#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export AUDIT_TEST_PREFIX="phase3-e2e-$(date +%s)-$$-"
compose=(docker compose -p allimedia-audit-tests -f compose.crawler-test.yaml -f compose.audit-test.yaml)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then
        "${compose[@]}" logs --tail 50 crawler audit-queue || true
    fi
    "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build
"${compose[@]}" up -d --wait crawler audit-queue
"${compose[@]}" run --rm --no-deps audit-app
