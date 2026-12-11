#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
bash scripts/test-browser-compose.sh
export BROWSER_TEST_PREFIX="browser-queue-$(date +%s)-$$:"
compose=(docker compose -p allimedia-browser-queue-tests -f compose.browser-queue-test.yaml --profile browser)
cleanup() {
    status=$?
    "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/restart.php cleanup || true
    if [[ "$status" -ne 0 ]]; then "${compose[@]}" logs --tail 30 browser consumer || true; fi
    cleanup_status=0
    "${compose[@]}" stop consumer || cleanup_status=1
    "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/cleanup.php || cleanup_status=1
    "${compose[@]}" down --volumes --remove-orphans || cleanup_status=1
    if [[ "$status" -ne 0 ]]; then exit "$status"; fi
    exit "$cleanup_status"
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build browser
"${compose[@]}" up -d --wait --wait-timeout 60 --scale consumer=2 browser consumer
timeout 200 "${compose[@]}" run --rm --no-deps driver
timeout 25 "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/restart.php prepare
"${compose[@]}" restart browser
"${compose[@]}" up -d --wait --wait-timeout 60 browser
timeout 90 "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/restart.php restart-browser
"${compose[@]}" up -d --wait --wait-timeout 60 browser
timeout 25 "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/restart.php prepare
"${compose[@]}" kill --signal SIGKILL consumer
"${compose[@]}" up -d --scale consumer=2 consumer
timeout 90 "${compose[@]}" run --rm --no-deps driver php tests/Integration/BrowserQueue/restart.php restart-consumer
timeout 45 "${compose[@]}" exec -T browser node /worker/network-test.mjs
"${compose[@]}" exec -T browser node -e 'const fs=require("node:fs");if(fs.readdirSync("/tmp").some(x=>/^session-/.test(x)))process.exit(1);console.log("OK žádné dočasné relace po testech")'
"${compose[@]}" exec -T browser node -e 'const fs=require("node:fs");const count=()=>fs.readdirSync("/proc").filter(x=>/^\d+$/.test(x)).filter(x=>{try{return /\((chrome|chromium)[^)]*\)/.test(fs.readFileSync("/proc/"+x+"/stat","utf8"))}catch{return false}}).length;(async()=>{for(let i=0;i<50;i++){if(count()===0){console.log("OK žádné osiřelé ani zombie procesy Chromia");return}await new Promise(r=>setTimeout(r,100))}process.exit(1)})()'
