#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
if [[ "$(pwd -P)" == /mnt/[a-z]/* ]]; then
    echo 'Přesuňte klon do linuxového souborového systému WSL2 a spusťte inicializaci znovu.' >&2
    exit 1
fi

docker build --target development -f docker/php/Dockerfile -t allimedia-audit-php:dev .
docker run --rm -v "$PWD:/var/www/html" allimedia-audit-php:dev php scripts/init-env.php
docker compose config --quiet
docker compose run --rm --no-deps composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps node npm ci
docker compose run --rm --no-deps node npm run build
docker compose up -d --build postgres redis mailpit app
docker compose exec -T app php artisan migrate --no-interaction
docker compose up -d --build --wait
docker compose exec -T app php artisan app:check-infrastructure
echo 'Aplikace: http://localhost:8080; vlastníka vytvoříte příkazem docker compose exec app php artisan app:create-owner.'
