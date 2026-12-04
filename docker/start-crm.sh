#!/usr/bin/env bash
set -eu

php artisan config:clear

if [[ "${CRM_MIGRATE_ON_START:-${RENDER:-false}}" == "true" ]]; then
    php artisan migrate --force --no-interaction
fi

serve() {
    exec env PHP_CLI_SERVER_WORKERS=2 php artisan serve --no-reload --host=0.0.0.0 --port="${PORT:-10000}"
}

if [[ "${CRM_EMBEDDED_WORKERS:-true}" != "true" ]]; then
    serve
fi

serve &
web=$!
php artisan whatsapp:work inbound &
inbound=$!
php artisan whatsapp:work outbound &
outbound=$!
trap 'kill "$web" "$inbound" "$outbound" 2>/dev/null || true; wait || true' EXIT
trap 'exit 0' TERM INT

# Let the container supervisor restart the group if any essential process exits.
wait -n
exit 1
