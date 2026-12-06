#!/bin/sh
set -e
# Wait for MySQL, run migrations once per start, seed on first boot only.
if [ "$RUN_MIGRATIONS" = "true" ]; then
  until php artisan migrate --force >/dev/null 2>&1; do echo "Waiting for the database..."; sleep 3; done
  php artisan migrate --force
  if [ ! -f storage/app/.seeded ]; then php artisan db:seed --force && touch storage/app/.seeded; fi
  php artisan storage:link >/dev/null 2>&1 || true
fi
exec "$@"
