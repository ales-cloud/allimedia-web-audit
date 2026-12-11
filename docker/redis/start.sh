#!/bin/sh
set -eu
umask 077
secret=/run/secrets/redis_password
test -r "$secret" || { printf '%s\n' 'redis_secret_unavailable' >&2; exit 1; }
password=$(cat "$secret")
test "${#password}" -eq 64 || exit 1
case "$password" in *[!a-f0-9]*) exit 1;; esac
printf 'bind 0.0.0.0 ::\nprotected-mode yes\nrequirepass %s\nappendonly yes\ndir /data\nmaxmemory 256mb\nmaxmemory-policy noeviction\n' "$password" > /tmp/redis.conf
unset password
exec redis-server /tmp/redis.conf
