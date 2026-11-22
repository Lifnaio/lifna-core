#!/usr/bin/env bash
# Build Lifna Drupal runner images. Run this once on the host before provisioning real sites.
set -e

cd "$(dirname "$0")"

for version in 8.3 8.4; do
    docker build --pull --build-arg "PHP_VERSION=${version}" -t "lifna/drupal-runner:${version}" .
    echo "Built lifna/drupal-runner:${version}"
done

docker tag lifna/drupal-runner:8.4 lifna/drupal-runner:1.0
echo "Tagged lifna/drupal-runner:1.0 -> lifna/drupal-runner:8.4"
