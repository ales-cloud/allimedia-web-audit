#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
ids=$(docker compose ps -q app nginx postgres redis queue scheduler)
docker stats --no-stream --format '{{json .}}' $ids > storage/logs/capacity-resources-before-phase10.jsonl
df -B1 . > storage/logs/capacity-disk-phase10.txt
docker compose exec -T app php tests/Integration/Capacity/database.php > storage/logs/capacity-database-phase10.json
docker compose exec -T app php artisan tinker --execute='dump(["audits" => Queue::connection("redis")->size("audits"), "browser" => Queue::connection("redis")->size("browser"), "reports" => Queue::connection("redis")->size("reports")]);' > storage/logs/capacity-queues-phase10.txt
docker compose run --rm --no-deps --entrypoint node ui-tests tests/Integration/Capacity/pilot.mjs > storage/logs/capacity-phase10.json
docker stats --no-stream --format '{{json .}}' $ids > storage/logs/capacity-resources-after-phase10.jsonl
printf '%s\n' 'Omezený lokální pilot dokončen; výsledky v storage/logs/capacity-phase10.json.'
