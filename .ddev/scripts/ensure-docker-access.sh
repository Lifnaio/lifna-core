#!/usr/bin/env bash
# Prepare Docker access for Lifna's DDEV web container before any process tries
# to create, restart, or exec into tenant Drupal containers.
set -euo pipefail

/var/www/html/.ddev/scripts/install-docker-cli.sh

if [ ! -S /var/run/docker.sock ]; then
    echo "Docker socket missing at /var/run/docker.sock." >&2
    echo "Check .ddev/docker-compose.docker-sock.yaml and LIFNA_DOCKER_SOCK." >&2
    exit 1
fi

sudo chmod 666 /var/run/docker.sock 2>/dev/null || true

if ! docker version >/dev/null 2>&1; then
    echo "Docker socket is mounted but not usable from the DDEV web container." >&2
    echo "Check socket ownership/permissions and restart DDEV." >&2
    ls -l /var/run/docker.sock >&2 || true
    exit 1
fi
