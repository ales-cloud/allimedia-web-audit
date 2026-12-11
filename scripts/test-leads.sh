#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
compose=(docker compose -p allimedia-leads-tests -f compose.leads-test.yaml)
runtime=.artifacts/leads-test
mkdir -p "$runtime"
cleanup() {
    status=$?
    if [[ -f "$runtime/credentials.json" ]]; then
        "${compose[@]}" run --rm --no-deps seed cleanup || true
    fi
    "${compose[@]}" down --volumes --remove-orphans
    rm -f "$runtime/tls.key" "$runtime/ca.crt" "$runtime/wp-backup.sql" "$runtime/laravel-backup.dump"
    exit "$status"
}
trap cleanup EXIT
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -keyout "$runtime/tls.key" -out "$runtime/ca.crt" -subj /CN=api.leads.test -addext 'subjectAltName=DNS:api.leads.test' >/dev/null 2>&1
chmod 644 "$runtime/tls.key" "$runtime/ca.crt"
"${compose[@]}" run --rm --no-deps seed setup
"${compose[@]}" up -d --wait --wait-timeout 90 api tls database wordpress
"${compose[@]}" run --rm cli core install --url=http://wordpress --title='Allimedia Leads – test' --admin_user=phase9 --admin_password='Fixture-Only-Password-9!' --admin_email=owner@example.test --skip-email
"${compose[@]}" run --rm cli plugin activate allimedia-leads
"${compose[@]}" run --rm --user 0:0 --entrypoint sh cli -c 'chown 33:33 /privacy-ledger && chmod 700 /privacy-ledger'
"${compose[@]}" run --rm cli allimedia-leads ledger-init
"${compose[@]}" run --rm cli eval '$args = ["setup"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["verify"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["preserved"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli eval '$args = ["lost-cursor"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm seed rotate-generation
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["preserved"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli eval '$args = ["recovery-failure"]; require "/test-code/plugin.php";'
"${compose[@]}" stop api
if "${compose[@]}" run --rm cli allimedia-leads sync; then
    printf '%s\n' 'FAIL: výpadek API byl označen za úspěch.' >&2
    exit 1
fi
"${compose[@]}" up -d --wait api
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["preserved"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm seed revoke-consent
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["deleted"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm seed restore-consent
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm cli eval '$args = ["lost-local-data"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm ui
umask 077
"${compose[@]}" exec -T database mariadb-dump -uroot -pfixture_root_only --single-transaction --skip-comments leads_fixture > "$runtime/wp-backup.sql"
docker compose exec -T postgres pg_dump -U audit -d allimedia_audit_test -Fc > "$runtime/laravel-backup.dump"
"${compose[@]}" run --rm cli eval '$args = ["privacy"]; require "/test-code/plugin.php";'
"${compose[@]}" stop api
"${compose[@]}" exec -T database mariadb -uroot -pfixture_root_only leads_fixture < "$runtime/wp-backup.sql"
"${compose[@]}" run --rm cli eval '$args = ["restored-erased"]; require "/test-code/plugin.php";'
"${compose[@]}" up -d --wait api
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm seed verify-erased
"${compose[@]}" stop api
docker compose exec -T postgres pg_restore -U audit -d allimedia_audit_test --clean --if-exists --exit-on-error < "$runtime/laravel-backup.dump"
"${compose[@]}" run --rm seed recover
"${compose[@]}" up -d --wait api
"${compose[@]}" run --rm cli allimedia-leads sync
"${compose[@]}" run --rm seed verify-erased
"${compose[@]}" run --rm cli eval '$args = ["after-restore"]; require "/test-code/plugin.php";'
rm -f "$runtime/wp-backup.sql" "$runtime/laravel-backup.dump"
"${compose[@]}" run --rm cli eval '$args = ["security"]; require "/test-code/plugin.php";'
"${compose[@]}" run --rm cli plugin deactivate allimedia-leads
"${compose[@]}" run --rm cli plugin activate allimedia-leads
"${compose[@]}" run --rm cli eval '$args = ["final"]; require "/test-code/plugin.php";'
