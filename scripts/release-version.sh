#!/usr/bin/env bash
# Prints LIFNA_APP_VERSION and LIFNA_APP_VERSION_URL for the release tag on the
# checked-out commit, or nothing when it has none. A host's checkout often has
# no tags, so they are read from the repository.
set -euo pipefail

repository="${LIFNA_RELEASE_REPOSITORY:-https://github.com/lifnaio/lifna-core}"
sha="$(git rev-parse HEAD)"

# An annotated tag has a second line ending in ^{} with the commit it points at.
version="$(GIT_TERMINAL_PROMPT=0 timeout 20 git ls-remote --tags "$repository" 'v*' \
  | awk -v sha="$sha" '$1 == sha { sub("refs/tags/", "", $2); sub(/\^\{\}$/, "", $2); print $2 }' \
  | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$' | sort -V | tail -n 1 || true)"

if [ -n "$version" ]; then
  printf '\nLIFNA_APP_VERSION=%s\nLIFNA_APP_VERSION_URL=%s/releases/tag/%s\n' "$version" "$repository" "$version"
fi
