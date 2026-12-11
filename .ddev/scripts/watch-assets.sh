#!/usr/bin/env bash
# Builds Lifna's CSS into public/build and rebuilds on change. A watch build
# rather than the Vite dev server, so no extra port or HTTPS setup is needed.
set -e

cd /var/www/html

lock_hash="$(sha1sum package-lock.json | cut -d' ' -f1)"
if [ ! -f node_modules/.lifna-lock-hash ] || [ "$(cat node_modules/.lifna-lock-hash)" != "$lock_hash" ]; then
    echo "[lifna] Installing frontend deps..."
    npm ci --no-audit --no-fund
    echo "$lock_hash" > node_modules/.lifna-lock-hash
fi

exec npx vite build --watch
