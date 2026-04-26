#!/usr/bin/env bash
# Start Traefik for Lifna local development.
set -e

cd "$(dirname "$0")"

# Ensure the shared network exists before Traefik starts
if ! docker network inspect lifna-net >/dev/null 2>&1; then
    docker network create lifna-net
    echo "Created network: lifna-net"
fi

docker compose up -d
echo "Traefik running."
echo "  Sites:     http://<slug>.lifna.test:8080"
echo "  Dashboard: http://localhost:8081"
