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
# Signal: the owner links their own account by QR. signal-cli keeps its keys in /state/signal and listens on
# 127.0.0.1 only (its HTTP API has no authentication). Off where the image has no signal-cli (arm64).
if [[ -x /usr/local/bin/signal-cli ]] && ! grep -q '^BRIDGE_SIGNAL_ENABLED=false' .env && [[ ${BRIDGE_SIGNAL_ENABLED:-true} != false ]]; then
    export BRIDGE_SIGNAL_ENABLED=true SIGNAL_CLI_URL=http://127.0.0.1:8091 SIGNAL_DATA_DIR=/state/signal
    mkdir -p /state/signal
else
    export BRIDGE_SIGNAL_ENABLED=false
fi
trap 'exit 0' TERM INT
trap 'kill $(jobs -pr) 2>/dev/null || true; wait || true' EXIT
php-fpm -F &
caddy run --config /app/runtime/Caddyfile --adapter caddyfile &
php artisan queue:work --sleep=1 --timeout=75 &
php artisan schedule:work &
(cd ../baileys-service && exec node --env-file=/state/service.env src/index.js) &
if [[ $BRIDGE_SIGNAL_ENABLED == true ]]; then
    # Each runs in its own restart loop: a Signal failure never stops WhatsApp, Telegram or Slack (wait -n below).
    (while :; do
        signal-cli --config /state/signal --trust-new-identities always daemon --http 127.0.0.1:8091 \
            --receive-mode on-start --no-receive-stdout --ignore-stories --ignore-avatars --ignore-stickers || true
        sleep 15
    done) &
    # Replies from the Signal destination (reconnects by itself while signal-cli starts).
    (while :; do php artisan bridge:signal-listen || true; sleep 15; done) &
    # Waiting for a QR scan takes up to 85 s: a worker of its own keeps forwarding moving meanwhile.
    (while :; do php artisan queue:work --queue=signal-link --sleep=1 --timeout=90 --tries=1 || true; sleep 15; done) &
fi
wait -n || exit 1
exit 1
