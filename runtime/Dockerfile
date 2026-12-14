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
RUN printf '[www]\nlisten = 127.0.0.1:9000\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zzz-bridge.conf
COPY runtime/ /app/runtime/
ENV XDG_DATA_HOME=/state/certs XDG_CONFIG_HOME=/state/config
RUN chmod -R a+rX /app && chmod 600 .env && chmod 700 /state
USER www-data
RUN php artisan package:discover --ansi
ENTRYPOINT ["bash", "/app/runtime/start.sh"]
