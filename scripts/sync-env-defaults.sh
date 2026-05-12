#!/usr/bin/env bash
set -euo pipefail

EXAMPLE_FILE="${1:-.env.production.example}"
TARGET_FILE="${2:-.env}"

if [ ! -f "$EXAMPLE_FILE" ]; then
    echo "Missing example env file: $EXAMPLE_FILE" >&2
    exit 1
fi

if [ ! -f "$TARGET_FILE" ]; then
    cp "$EXAMPLE_FILE" "$TARGET_FILE"
    echo "Created $TARGET_FILE from $EXAMPLE_FILE"
    exit 0
fi

tmp_file="$(mktemp)"
trap 'rm -f "$tmp_file"' EXIT

awk -F= '
    /^[[:space:]]*#/ { next }
    /^[[:space:]]*$/ { next }
    /^[A-Za-z_][A-Za-z0-9_]*=/ { print $1 }
' "$TARGET_FILE" | sort -u > "$tmp_file"

missing_lines=""

while IFS= read -r line || [ -n "$line" ]; do
    case "$line" in
        ''|\#*) continue ;;
    esac

    if [[ "$line" =~ ^[A-Za-z_][A-Za-z0-9_]*= ]]; then
        key="${line%%=*}"
        if ! grep -qxF "$key" "$tmp_file"; then
            missing_lines="${missing_lines}${line}"$'\n'
        fi
    fi
done < "$EXAMPLE_FILE"

if [ -z "$missing_lines" ]; then
    echo "No new env keys to append to $TARGET_FILE"
    exit 0
fi

{
    printf '\n# Added by Lifna deploy on %s from %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$EXAMPLE_FILE"
    printf '%s' "$missing_lines"
} >> "$TARGET_FILE"

echo "Appended new env keys to $TARGET_FILE:"
printf '%s' "$missing_lines" | awk -F= '/^[A-Za-z_][A-Za-z0-9_]*=/ { print " - " $1 }'
