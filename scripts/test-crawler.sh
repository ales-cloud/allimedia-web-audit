#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
compose=(docker compose -p allimedia-crawler-tests -f compose.crawler-test.yaml)
cleanup() {
    status=$?
    if [[ "$status" -ne 0 ]]; then
        "${compose[@]}" logs --tail 40 crawler dns fixtures || true
    fi
    "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT
"${compose[@]}" config --quiet
"${compose[@]}" build
"${compose[@]}" up -d --wait crawler
"${compose[@]}" run --rm --no-deps checks
targets=()
for service in postgres redis nginx app mailpit; do
    container=$(docker compose ps -q "$service")
    if [[ -n "$container" ]]; then
        case "$service" in
            postgres) port=5432 ;;
            redis) port=6379 ;;
            nginx) port=8080 ;;
            app) port=9000 ;;
            mailpit) port=1025 ;;
        esac
        while read -r address; do
            if [[ -n "$address" ]]; then
                targets+=("$address:$port")
            fi
        done < <(docker inspect --format '{{range .NetworkSettings.Networks}}{{println .IPAddress}}{{end}}' "$container")
    fi
done
joined=$(IFS=,; echo "${targets[*]}")
"${compose[@]}" exec -T --user 1000 -e "CRAWLER_INTERNAL_TARGETS=$joined" crawler php /worker/tests/network-probe.php
"${compose[@]}" exec -T crawler iptables -nvx -L OUTPUT
"${compose[@]}" exec -T crawler ip6tables -nvx -L OUTPUT
"${compose[@]}" ps
