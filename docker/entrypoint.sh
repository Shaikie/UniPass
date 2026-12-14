#!/bin/sh
set -eu
cd /app
for dir in storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; do
    if ! mkdir -p "$dir" || [ ! -w "$dir" ]; then
        printf 'UniPass: %s must be writable by container UID %s. Check LOCAL_UID/LOCAL_GID and checkout ownership.\n' "$dir" "$(id -u)" >&2
        exit 1
    fi
done
exec docker-php-entrypoint "$@"
