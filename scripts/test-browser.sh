#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
compose=(docker compose -p allimedia-browser-tests -f compose.browser-test.yaml --profile browser)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then "${compose[@]}" logs --tail 20 browser || true; fi
    "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build browser
"${compose[@]}" up -d --wait --wait-timeout 60 browser
timeout 180 "${compose[@]}" run --rm --no-deps driver
timeout 45 "${compose[@]}" exec -T browser node /worker/network-test.mjs
