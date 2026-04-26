#!/usr/bin/env bash
# Build the Lifna Drupal runner image. Run this once on the host before provisioning real sites.
set -e

cd "$(dirname "$0")"
docker build -t lifna/drupal-runner:1.0 .
echo "Built lifna/drupal-runner:1.0"
