#!/usr/bin/env bash
# Install shell-broker dependencies inside the DDEV web container.
# Idempotent: skips npm install if node_modules + .lifna-installed marker present.
# node-pty has a native build step that needs python3 + g++ — DDEV web image already
# has both, but the install can take 30-60s, so we cache via the marker file.
set -e

cd /var/www/html/services/shell-broker

if [ -d node_modules ] && [ -f node_modules/.lifna-installed ]; then
    exit 0
fi

echo "[lifna] Installing shell-broker deps (node-pty needs native build)..."
npm install --no-audit --no-fund --omit=dev
touch node_modules/.lifna-installed
echo "[lifna] shell-broker ready."
