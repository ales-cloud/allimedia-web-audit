#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
compose=(docker compose -p allimedia-pdf-tests -f compose.pdf-test.yaml --profile pdf)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then "${compose[@]}" logs --tail 20 pdf || true; fi
    "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build pdf driver
"${compose[@]}" up -d --wait --wait-timeout 60 pdf
timeout 180 "${compose[@]}" run --rm --no-deps driver
timeout 45 "${compose[@]}" exec -T pdf node /worker/network-test.mjs
"${compose[@]}" up -d scheduler
sleep 65
"${compose[@]}" stop -t 5 scheduler
timeout 30 "${compose[@]}" run --rm --no-deps driver php tests/Integration/Pdf/maintenance.php outage
"${compose[@]}" start scheduler
sleep 65
timeout 30 "${compose[@]}" run --rm --no-deps driver php tests/Integration/Pdf/maintenance.php recovery
