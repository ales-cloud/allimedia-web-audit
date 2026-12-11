#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export MANUAL_TEST_PREFIX="allimedia_manual_tests_$(date +%s)_$$:"
compose=(docker compose -p allimedia-manual-tests -f compose.manual-test.yaml --profile tools --profile browser)
if [[ "${MANUAL_LIVE_TEST:-0}" == 1 ]]; then
    compose+=(-f compose.crawler-test.yaml -f compose.manual-live-test.yaml)
fi
runtime=.artifacts/manual-test
mkdir -p "$runtime"
# Pouze lokální veřejná fixture metadata; podpisové registry mají vlastní režim 0600.
chmod 1777 "$runtime"
cleanup() {
    status=$?
    if [[ "$status" -ne 0 && "${MANUAL_LIVE_TEST:-0}" == 1 ]]; then "${compose[@]}" logs --tail 25 audit-consumer browser-consumer pdf-consumer crawler browser || true; fi
    if [[ -f "$runtime/local-state.json" ]]; then "${compose[@]}" run --rm local cleanup || true; fi
    "${compose[@]}" down --volumes --remove-orphans
    rm -f "$runtime/wp-backup.sql" "$runtime/local-registry.json" "$runtime/local-state.json"
    chmod 755 "$runtime"
    exit "$status"
}
trap cleanup EXIT
"${compose[@]}" up -d --wait --wait-timeout 90 database wordpress mailpit
"${compose[@]}" run --rm cli core install --url=http://wordpress --title='Allimedia ruční audit – test' --admin_user=manual --admin_password='Fixture-Only-Manual-10C!' --admin_email=owner@example.test --skip-email
"${compose[@]}" run --rm cli plugin activate allimedia-leads
"${compose[@]}" run --rm cli eval '$args = ["activation"]; require "/test-code/permissions.php";'
"${compose[@]}" run --rm --user 0:0 --entrypoint sh cli -c 'chown 33:33 /private && chmod 700 /private'
"${compose[@]}" run --rm cli allimedia-leads manual-init
"${compose[@]}" run --rm cli eval '$args = ["setup"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli eval '$args = ["contracts"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli eval '$args = ["upgrade-pending"]; require "/test-code/permissions.php";'
"${compose[@]}" run --rm ui
"${compose[@]}" run --rm cli eval '$args = ["upgrade-verified"]; require "/test-code/permissions.php";'
if [[ "${MANUAL_LIVE_TEST:-0}" == 1 ]]; then
    "${compose[@]}" run --rm cli eval '$args = ["live-export"]; require "/test-code/plugin.php";'
    "${compose[@]}" build fixtures dns crawler browser
    "${compose[@]}" up -d --wait --wait-timeout 90 fixtures dns crawler browser
    "${compose[@]}" run --rm local prepare
    "${compose[@]}" up -d audit-consumer browser-consumer pdf-consumer
fi
"${compose[@]}" run --rm local import
"${compose[@]}" run --rm cli eval '$args = ["result"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm -e MANUAL_UI_STAGE=delivery ui
umask 077
"${compose[@]}" exec -T database mariadb-dump -uroot -pfixture_root_only --single-transaction --skip-comments manual_fixture > "$runtime/wp-backup.sql"
"${compose[@]}" run --rm cli eval '$args = ["erase"]; require "/test-code/plugin.php";'
"${compose[@]}" exec -T database mariadb -uroot -pfixture_root_only manual_fixture < "$runtime/wp-backup.sql"
"${compose[@]}" run --rm cli eval '$args = ["restored"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm local erase
"${compose[@]}" run --rm cli eval '$args = ["retention"]; require "/test-code/plugin.php";'
if [[ "${MANUAL_LIVE_TEST:-0}" == 1 ]]; then
    "${compose[@]}" exec -T browser node /worker/network-test.mjs
    "${compose[@]}" exec -T --user 1000 crawler php /worker/tests/network-probe.php
    "${compose[@]}" exec -T crawler iptables -nvx -L OUTPUT
    "${compose[@]}" exec -T crawler ip6tables -nvx -L OUTPUT
fi
printf '%s\n' 'Ruční WordPress/Laravel workflow prošlo bez API spojení, veřejných webů a produkční pošty.'
