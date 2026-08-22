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

env_value() {
    awk -F= -v key="$1" '$1 == key { value = substr($0, index($0, "=") + 1); gsub(/^"|"$/, "", value); print value }' "$TARGET_FILE" | tail -n 1
}

set_env_value() {
    local key="$1"
    local value="$2"

    if grep -qE "^${key}=" "$TARGET_FILE"; then
        tmp_update="$(mktemp)"
        awk -F= -v key="$key" -v replacement="${key}=${value}" '
            $1 == key { print replacement; next }
            { print }
        ' "$TARGET_FILE" > "$tmp_update"
        mv "$tmp_update" "$TARGET_FILE"
    else
        printf '%s=%s\n' "$key" "$value" >> "$TARGET_FILE"
    fi
}

migrate_resend_starttls_defaults() {
    if [ "$(env_value MAIL_HOST)" = "smtp.resend.com" ] && [ "$(env_value MAIL_PORT)" = "465" ]; then
        set_env_value MAIL_SCHEME null
        set_env_value MAIL_PORT 587
        set_env_value MAIL_ENCRYPTION tls
        echo "Updated Resend app SMTP defaults to STARTTLS on port 587."
    fi

    if [ "$(env_value LIFNA_SMTP_HOST)" = "smtp.resend.com" ] && [ "$(env_value LIFNA_SMTP_PORT)" = "465" ]; then
        set_env_value LIFNA_SMTP_PORT 587
        set_env_value LIFNA_SMTP_ENCRYPTION tls
        echo "Updated Resend tenant relay defaults to STARTTLS on port 587."
    fi
}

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
    migrate_resend_starttls_defaults
    exit 0
fi

{
    printf '\n# Added by Lifna deploy on %s from %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$EXAMPLE_FILE"
    printf '%s' "$missing_lines"
} >> "$TARGET_FILE"

echo "Appended new env keys to $TARGET_FILE:"
printf '%s' "$missing_lines" | awk -F= '/^[A-Za-z_][A-Za-z0-9_]*=/ { print " - " $1 }'

migrate_resend_starttls_defaults
