# syntax=docker/dockerfile:1

# ---------- Stage 1: PHP dependencies ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY . .
RUN composer dump-autoload --optimize --no-dev

# ---------- Stage 2: base runtime ----------
FROM php:8.4-fpm-alpine AS base
RUN apk add --no-cache bash curl icu-libs libzip oniguruma libpq \
 && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS icu-dev libzip-dev oniguruma-dev libpq-dev linux-headers \
 && docker-php-ext-install pdo_mysql pdo_pgsql pgsql mbstring intl zip pcntl bcmath opcache \
 && pecl install redis \
 && docker-php-ext-enable redis \
 && apk del .build-deps
WORKDIR /var/www/html
COPY docker/php/local.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# ---------- Stage 3: React/Vite build ----------
FROM base AS frontend
RUN apk add --no-cache nodejs npm
COPY --from=vendor /app /var/www/html
RUN npm ci && npm run build

# ---------- Stage 4a: local development image ----------
FROM base AS local
RUN apk add --no-cache nodejs npm
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

# ---------- Stage 4b: production image ----------
FROM base AS production
COPY --from=vendor /app /var/www/html
COPY --from=frontend /var/www/html/public/build /var/www/html/public/build
RUN chown -R www-data:www-data storage bootstrap/cache
ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]

# ---------- Stage 4c: production web server ----------
FROM nginx:alpine AS web
COPY --from=production /var/www/html/public /var/www/html/public
# also copy your nginx config to /etc/nginx/conf.d/default.conf
