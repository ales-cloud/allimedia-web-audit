#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
name="allimedia-phase10-redis-test-$$"
cleanup() { docker rm -f "$name" >/dev/null 2>&1 || true; }
trap cleanup EXIT
image=redis:7.4-alpine@sha256:858f009f9709ce576febc734aa78b8f6d624b82571f9ddb6bda4377c833b3499
# Známé testovací heslo, výhradně izolovaný dočasný Redis bez sítě a bez svazku produkce.
docker run -d --name "$name" --network none --user 999:1000 --read-only --cap-drop ALL --security-opt no-new-privileges --memory 384m --cpus 0.5 --pids-limit 32 \
    --tmpfs /tmp:uid=999,gid=1000,mode=0700 --tmpfs /data:uid=999,gid=1000,mode=0700 \
    -v "$PWD/docker/redis/start.sh:/opt/start.sh:ro" -v "$PWD/tests/Fixtures/redis-password-fixture:/run/secrets/redis_password:ro" "$image" sh /opt/start.sh >/dev/null
for attempt in {1..20}; do
    if docker exec "$name" sh -c 'REDISCLI_AUTH="$(cat /run/secrets/redis_password)" redis-cli ping' | grep -q PONG; then break; fi
    sleep 0.2
done
docker exec "$name" redis-cli ping | grep -q NOAUTH
docker exec "$name" sh -c 'REDISCLI_AUTH="$(cat /run/secrets/redis_password)" redis-cli ping' | grep -q PONG
docker run --rm --network "container:$name" --user 1000:1000 --read-only --cap-drop ALL --security-opt no-new-privileges \
    -v "$PWD/tests/Fixtures/redis-password-fixture:/run/secrets/redis_password:ro" allimedia-audit-php:dev php -r '$r=new Redis(); $r->connect("127.0.0.1",6379,2); $r->auth(trim(file_get_contents("/run/secrets/redis_password"))); if (!$r->ping()) exit(1); echo "PASS: PHP Redis ověřen přes tajemství ze souboru.\n";'
printf '%s\n' 'PASS: Neautorizovaný klient odmítnut; autorizovaný klient funguje; žádná veřejná síť ani port.'
