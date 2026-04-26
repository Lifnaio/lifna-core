#!/usr/bin/env bash
# One-shot setup for the Lifna real-provisioning stack (host-side).
# Run this on the macOS / Linux host BEFORE creating sites in the Lifna UI.
set -e

cd "$(dirname "$0")/.."

echo "==> Building lifna/drupal-runner image..."
docker/drupal-runner/build.sh

echo "==> Ensuring lifna-net network exists..."
if ! docker network inspect lifna-net >/dev/null 2>&1; then
    docker network create lifna-net
fi

echo "==> Starting Traefik..."
docker/traefik/up.sh

cat <<EOF

==============================================================
Lifna real-provisioning stack is up.

Sites will be reachable at:
  http://<slug>.lifna.test:8080

Add this line to /etc/hosts (one-time, sudo required):
  127.0.0.1  lifna.test \
    drupal.lifna.test develop.drupal.lifna.test

Or use dnsmasq to wildcard *.lifna.test → 127.0.0.1.

Traefik dashboard: http://localhost:8081
==============================================================
EOF
