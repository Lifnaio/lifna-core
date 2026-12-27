#!/usr/bin/env bash
# Build command for Laravel Cloud: bash scripts/laravel-cloud-build.sh
# Laravel Cloud marks the build step "Finished with errors" when commands write
# to stderr, and Composer writes all of its progress there. Merging stderr into
# stdout keeps the log readable; set -e still fails the build on a real error.
set -euo pipefail
exec 2>&1

composer install --no-dev --optimize-autoloader --no-interaction --no-progress
npm ci --no-audit --no-fund
npm run build

# The app shows its release number, so find the version tag of this commit. A commit without one, or a
# lookup that fails, leaves the number out and never stops the deploy.
bash scripts/release-version.sh >> .env || true

php artisan optimize
