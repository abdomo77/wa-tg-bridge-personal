#!/bin/bash
set -euo pipefail
umask 077
cd /app/backend
exec 9>/state/running.lock
flock -n 9 || { echo "Personal Bridge is already running. الجسر يعمل بالفعل"; exit 1; }
php ../runtime/init.php
export DB_DATABASE=/state/database.sqlite
export BAILEYS_DATA_DIR=/state/whatsapp
php artisan migrate --force --no-interaction
if [[ -n "${BRIDGE_DOMAIN:-}" ]]; then
    export APP_URL="https://$BRIDGE_DOMAIN" SESSION_SECURE_COOKIE=true SANCTUM_STATEFUL_DOMAINS="$BRIDGE_DOMAIN"
    export INTERNAL_BIND="bind 127.0.0.1"
    export EXTRA_SITE="/app/runtime/domain.caddy"
fi
if [[ ${1:-} == setup ]]; then
    exec php artisan bridge:welcome
fi
php artisan bridge:welcome --check
if ! grep -q '^TG_API_ID=$' /state/service.env; then
    export BRIDGE_DESTINATIONS=telegram,slack
else
    export BRIDGE_DESTINATIONS=slack
fi
trap 'exit 0' TERM INT
trap 'kill $(jobs -pr) 2>/dev/null || true; wait || true' EXIT
php-fpm -F &
caddy run --config /app/runtime/Caddyfile --adapter caddyfile &
php artisan queue:work --sleep=1 --timeout=75 &
php artisan schedule:work &
(cd ../baileys-service && exec node --env-file=/state/service.env src/index.js) &
wait -n || exit 1
exit 1
