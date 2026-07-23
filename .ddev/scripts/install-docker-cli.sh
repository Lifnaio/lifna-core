#!/usr/bin/env bash
# Install the Docker CLI binary inside the DDEV web container.
# Idempotent: skips if docker is already on PATH.
set -e

if command -v docker >/dev/null 2>&1; then
    exit 0
fi

LOCK_DIR=/tmp/lifna-docker-cli-install.lock
while ! mkdir "$LOCK_DIR" 2>/dev/null; do
    sleep 1
    if command -v docker >/dev/null 2>&1; then
        exit 0
    fi
done
trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT

if command -v docker >/dev/null 2>&1; then
    exit 0
fi

ARCH=$(uname -m)
case "$ARCH" in
    x86_64)  DOCKER_ARCH=x86_64 ;;
    aarch64) DOCKER_ARCH=aarch64 ;;
    arm64)   DOCKER_ARCH=aarch64 ;;
    *) echo "Unsupported arch: $ARCH" >&2; exit 1 ;;
esac

VERSION=27.3.1
URL="https://download.docker.com/linux/static/stable/${DOCKER_ARCH}/docker-${VERSION}.tgz"

echo "Installing Docker CLI ${VERSION} (${DOCKER_ARCH})..."
WORK_DIR=$(mktemp -d /tmp/lifna-docker-cli.XXXXXX)
sudo curl -fsSL "$URL" -o "$WORK_DIR/docker.tgz"
sudo tar -xzf "$WORK_DIR/docker.tgz" -C "$WORK_DIR"
sudo mv "$WORK_DIR/docker/docker" /usr/local/bin/docker
sudo chmod +x /usr/local/bin/docker
sudo rm -rf "$WORK_DIR"

echo "Docker CLI installed: $(docker --version)"
