#!/bin/sh
# Runs INSIDE the Linux container, so it is a POSIX shell script (not PowerShell).
set -e

if [ ! -d vendor ] || [ -z "$(ls -A vendor 2>/dev/null)" ]; then
  [ -x /usr/bin/composer ] && composer install --no-interaction --prefer-dist
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache  # no {a,b} braces: this is busybox sh
chown -R www-data:www-data storage bootstrap/cache 2>/dev/null || true

# Only the main php-fpm container runs migrations
if [ "$1" = "php-fpm" ] && [ "${RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
fi

exec "$@"
