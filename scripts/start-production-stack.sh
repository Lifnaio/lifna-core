#!/usr/bin/env bash
set -euo pipefail

project_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
socket=/var/run/docker.sock
if [ ! -S "$socket" ]; then
    echo "Docker socket missing at $socket" >&2
    exit 1
fi

# Socket group IDs belong to the host and need not exist in the broker image.
socket_gid="$(stat -c '%g' "$socket")"
override="$(mktemp)"
trap 'rm -f "$override"' EXIT
printf 'services:\n  shell-broker:\n    group_add:\n      - "%s"\n' "$socket_gid" > "$override"

compose=(docker compose --env-file "$project_dir/.env"
    --project-directory "$project_dir/docker/traefik"
    -f "$project_dir/docker/traefik/docker-compose.production.yml" -f "$override")

"${compose[@]}" up -d --build "$@"
# Deployment can arrive on stdin over SSH; Compose must not consume its remaining commands.
"${compose[@]}" exec -T shell-broker docker version </dev/null
