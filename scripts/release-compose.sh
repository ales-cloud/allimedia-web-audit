#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
export RUNTIME_DOCKERFILE=docker/release/Dockerfile PHP_BUILD_TARGET=runtime NGINX_BUILD_TARGET=web
export APP_STORAGE_PATH=./storage PG_STORAGE_PATH=./.runtime/postgres REDIS_STORAGE_PATH=./.runtime/redis
exec docker compose --env-file .env.production -f compose.production.yaml "$@"
