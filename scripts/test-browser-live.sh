#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export BROWSER_TEST_PREFIX="browser-live-$(date +%s)-$$:"
compose=(docker compose -p allimedia-browser-live-tests -f compose.crawler-test.yaml -f compose.browser-live-test.yaml --profile browser)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then "${compose[@]}" logs --tail 30 crawler browser || true; fi
    "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build fixtures dns crawler browser
"${compose[@]}" up -d --wait --wait-timeout 90 fixtures dns crawler browser
timeout 240 "${compose[@]}" run --rm --no-deps driver
timeout 45 "${compose[@]}" exec -T browser node /worker/network-test.mjs
"${compose[@]}" exec -T --user 1000 crawler php /worker/tests/network-probe.php
"${compose[@]}" exec -T crawler iptables -nvx -L OUTPUT
"${compose[@]}" exec -T crawler ip6tables -nvx -L OUTPUT
