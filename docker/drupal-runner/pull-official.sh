#!/usr/bin/env bash
# Pull Docker official images, e.g. `pull-official.sh php:8.4-apache composer:2`, and tag each with the
# ECR Public name our Dockerfiles use, so a following `docker build` (without --pull) finds them locally.
# ECR Public and Docker Hub both refuse shared CI machines with 429 at times. Google's mirror comes last
# because it is a cache of Docker Hub and can be a little behind.
set -euo pipefail

canonical="public.ecr.aws/docker/library"
sources=("$canonical" "$canonical" "$canonical" docker.io/library mirror.gcr.io/library)
wait_seconds="${PULL_RETRY_SECONDS:-15}"

pull_one() {
    local image="$1" source previous=""
    for source in "${sources[@]}"; do
        if [ "$source" = "$previous" ]; then
            sleep "$wait_seconds"
        fi
        previous="$source"
        if docker pull "${source}/${image}"; then
            if [ "$source" != "$canonical" ]; then
                docker tag "${source}/${image}" "${canonical}/${image}"
            fi
            echo "Using ${image} from ${source}"
            return 0
        fi
        echo "Could not pull ${image} from ${source}" >&2
    done
    echo "No registry would serve ${image}." >&2
    return 1
}

for image in "$@"; do
    pull_one "$image"
done
