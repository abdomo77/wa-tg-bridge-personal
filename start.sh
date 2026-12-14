#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
if ! docker info >/dev/null 2>&1 || ! docker compose version >/dev/null 2>&1; then
    echo 'Start Docker with Compose first • شغّل Docker مع Compose أولاً' >&2
    exit 1
fi
if [[ ! -f .bridge.env ]]; then
    echo 'Server: enter your domain without https:// • للسيرفر اكتب الدومين فقط'
    echo 'This computer only: press Enter • للتشغيل على جهازك فقط اضغط Enter'
    while true; do
        read -r -p 'Domain: ' domain
        [[ -z "$domain" ]] && break
        if [[ "$domain" =~ ^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,63}$ ]]; then break; fi
        echo 'Example • مثال  bridge.example.org'
    done
    domain=$(printf '%s' "$domain" | tr '[:upper:]' '[:lower:]')
    printf 'BRIDGE_DOMAIN=%s\n' "$domain" > .bridge.env
    if [[ -n "$domain" ]]; then
        printf 'BRIDGE_HTTP=80:8080\nBRIDGE_HTTPS=443:8443\n' >> .bridge.env
    fi
fi
domain=$(sed -n 's/^BRIDGE_DOMAIN=//p' .bridge.env)
compose() { docker compose --env-file .bridge.env "$@"; }
url=http://127.0.0.1:8000
if [[ -n "$domain" ]]; then url="https://$domain"; fi
if [[ ${1:-} == --telegram ]]; then
    compose stop bridge
    compose run --rm --no-deps --entrypoint bash bridge -c 'export DB_DATABASE=/state/database.sqlite; php ../runtime/init.php && php artisan bridge:welcome --telegram'
elif [[ -z "$(compose ps -q --status running bridge)" ]]; then
    echo 'Preparing Personal Bridge • جاري تجهيز الجسر'
    compose build
    compose run --rm --no-deps bridge setup
fi
compose up -d --wait --wait-timeout 120
echo "Open • افتح  $url"
if [[ -z "$domain" && "$(uname)" == Darwin ]]; then open "$url" || true; fi
