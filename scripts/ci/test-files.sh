#!/usr/bin/env bash
# Lists one part of the test files: test-files.sh <part> <parts>. Every file lands in exactly one part.
set -euo pipefail
cd "$(dirname "$0")/../.."
find tests -name '*Test.php' | LC_ALL=C sort | awk -v part="$1" -v parts="$2" '(NR - 1) % parts == part - 1'
