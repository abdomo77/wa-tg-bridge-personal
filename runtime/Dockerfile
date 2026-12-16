# Set by BuildKit (Docker Compose v2): picks the signal-cli stage for this machine.
ARG TARGETARCH

FROM node:24-bookworm-slim AS ui
WORKDIR /ui
COPY backend/package*.json ./
RUN npm ci --no-audit --ignore-scripts
COPY backend/ ./
RUN npm run build

FROM node:24-bookworm-slim AS service
WORKDIR /service
COPY baileys-service/package*.json ./
RUN npm ci --omit=dev --no-audit --ignore-scripts
COPY baileys-service/ ./

# signal-cli for the Signal destination: the official native build (no Java). It exists for x86-64 only, and
# its Java build has no Linux arm64 library either, so arm64 images ship without it and Signal stays hidden.
# Update SIGNAL_CLI_VERSION every two or three months: Signal stops accepting old versions.
FROM debian:bookworm-slim AS signal-amd64
ARG SIGNAL_CLI_VERSION=0.14.11
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates curl \
    && curl -fsSL -o /tmp/signal-cli.tar.gz \
       "https://github.com/AsamK/signal-cli/releases/download/v${SIGNAL_CLI_VERSION}/signal-cli-${SIGNAL_CLI_VERSION}-Linux-native.tar.gz" \
    && mkdir -p /tmp/signal-cli /out && tar -xzf /tmp/signal-cli.tar.gz -C /tmp/signal-cli \
    && install -m 0755 "$(find /tmp/signal-cli -type f -name signal-cli | head -n1)" /out/signal-cli \
    && rm -rf /tmp/signal-cli /tmp/signal-cli.tar.gz /var/lib/apt/lists/*

FROM debian:bookworm-slim AS signal-arm64
RUN mkdir /out

FROM signal-${TARGETARCH} AS signal

FROM composer:2 AS composer
FROM caddy:2-alpine AS web
FROM php:8.4-fpm-bookworm
COPY --from=web /usr/bin/caddy /usr/local/bin/caddy
RUN apt-get update && apt-get install -y --no-install-recommends unzip libstdc++6 util-linux \
    && rm -r /var/lib/apt/lists/* && docker-php-ext-install pcntl
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=service /usr/local/bin/node /usr/local/bin/node
WORKDIR /app/backend
COPY backend/composer.* ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-scripts --no-autoloader --prefer-dist
COPY backend/ ./
RUN mkdir -p bootstrap/cache storage/logs /state \
    && mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views \
    && touch .env && chown -R www-data:www-data .env bootstrap/cache storage /state \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --optimize --no-scripts
COPY --from=ui /ui/public/build public/build
COPY --from=service /service /app/baileys-service
COPY --from=signal /out/ /usr/local/bin/
RUN printf '[www]\nlisten = 127.0.0.1:9000\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zzz-bridge.conf
COPY runtime/ /app/runtime/
ENV XDG_DATA_HOME=/state/certs XDG_CONFIG_HOME=/state/config
RUN chmod -R a+rX /app && chmod 600 .env && chmod 700 /state
USER www-data
RUN php artisan package:discover --ansi
ENTRYPOINT ["bash", "/app/runtime/start.sh"]
