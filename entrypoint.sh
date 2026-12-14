#!/bin/sh
set -e

cd /var/www/html

# Local bind-mount: install dependencies on first run.
if [ ! -d vendor ]; then
  composer install --no-interaction --prefer-dist
fi

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
chmod -R 777 storage bootstrap/cache 2>/dev/null || true

if [ -z "$APP_KEY" ] && [ -f .env ] && ! grep -q '^APP_KEY=base64' .env; then
  php artisan key:generate --force
fi

# Only the "app" service sets RUN_MIGRATIONS=true, so workers don't race it.
if [ "$RUN_MIGRATIONS" = "true" ]; then
  php artisan migrate --force
fi

exec "$@"

