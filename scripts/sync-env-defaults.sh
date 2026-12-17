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

    # Tenant relay mail leaves from Pods too, and DigitalOcean blocks 465 and 587 there.
    local relay_port
    relay_port="$(env_value LIFNA_SMTP_PORT)"
    if [ "$(env_value LIFNA_SMTP_HOST)" = "smtp.resend.com" ] && { [ "$relay_port" = "465" ] || [ "$relay_port" = "587" ]; }; then
        set_env_value LIFNA_SMTP_PORT 2587
        set_env_value LIFNA_SMTP_ENCRYPTION tls
        echo "Updated Resend tenant relay defaults to STARTTLS on port 2587."
    fi
}

migrate_shell_url_default() {
    [ "$(env_value APP_ENV)" = "production" ] || return 0

    local shell_url app_url
    shell_url="$(env_value LIFNA_SHELL_WS_URL)"
    app_url="$(env_value APP_URL)"
    case "$shell_url" in
        ws://localhost:9223|ws://localhost:9223/|ws://127.0.0.1:9223|ws://127.0.0.1:9223/)
            case "$app_url" in
                https://*)
                    app_url="${app_url#https://}"
                    set_env_value LIFNA_SHELL_WS_URL "wss://${app_url%/}/shell"
                    echo "Updated legacy shell URL to the production HTTPS endpoint."
                    ;;
            esac
            ;;
    esac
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
    migrate_shell_url_default
    exit 0
fi

{
    printf '\n# Added by Lifna deploy on %s from %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$EXAMPLE_FILE"
    printf '%s' "$missing_lines"
} >> "$TARGET_FILE"

echo "Appended new env keys to $TARGET_FILE:"
printf '%s' "$missing_lines" | awk -F= '/^[A-Za-z_][A-Za-z0-9_]*=/ { print " - " $1 }'

migrate_resend_starttls_defaults
migrate_shell_url_default
