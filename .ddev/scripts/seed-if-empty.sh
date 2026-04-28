#!/usr/bin/env bash
# Self-heal demo accounts on every `ddev start` (and after restart).
# If the users table is empty, run the seeder so dev login works without
# manual intervention. Runs idempotently — does nothing when users already exist.
set -e

cd /var/www/html

# Guard: only run if the app is bootable (DB reachable, migrations applied).
if ! php artisan migrate:status >/dev/null 2>&1; then
    echo "[lifna] DB not ready — skipping seed-if-empty."
    exit 0
fi

USER_COUNT=$(php artisan tinker --execute="echo App\\Models\\User::count();" 2>/dev/null | tail -1 | tr -d '\r\n ')
if [ -z "$USER_COUNT" ] || [ "$USER_COUNT" = "0" ]; then
    echo "[lifna] users table is empty — re-seeding demo accounts (admin@lifna.io / demo@example.com / agency@example.com)..."
    php artisan db:seed --class=DatabaseSeeder --no-interaction
else
    echo "[lifna] $USER_COUNT user(s) already in DB — skipping seed."
fi
