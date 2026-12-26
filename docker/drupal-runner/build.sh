#!/usr/bin/env bash
# Build Lifna Drupal runner images. Run this once on the host before provisioning real sites.
set -e

cd "$(dirname "$0")"

./pull-official.sh composer:2

# 8.3 is hidden from new sites but still built: existing sites run on it and it has
# upstream security support until the end of 2027.
for version in 8.3 8.4 8.5; do
    ./pull-official.sh "php:${version}-apache"
    # No --pull: the base images were fetched just now, maybe from another registry, and it would ask ECR again.
    # Also tagged with the published name, so hosts that build locally never need to pull it.
    docker build --build-arg "PHP_VERSION=${version}" -t "lifna/drupal-runner:${version}" -t "ghcr.io/lifnaio/drupal-runner:${version}" .
    echo "Built lifna/drupal-runner:${version}"
done

docker tag lifna/drupal-runner:8.4 lifna/drupal-runner:1.0
docker tag lifna/drupal-runner:8.4 ghcr.io/lifnaio/drupal-runner:1.0
echo "Tagged lifna/drupal-runner:1.0 -> lifna/drupal-runner:8.4"
