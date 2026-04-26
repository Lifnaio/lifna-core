#!/usr/bin/env bash
# Install the Docker CLI binary inside the DDEV web container.
# Idempotent: skips if docker is already on PATH.
set -e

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
sudo curl -fsSL "$URL" -o /tmp/docker.tgz
sudo tar -xzf /tmp/docker.tgz -C /tmp
sudo mv /tmp/docker/docker /usr/local/bin/docker
sudo chmod +x /usr/local/bin/docker
sudo rm -rf /tmp/docker /tmp/docker.tgz

echo "Docker CLI installed: $(docker --version)"
