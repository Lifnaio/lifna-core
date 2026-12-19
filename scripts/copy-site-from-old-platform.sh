#!/usr/bin/env bash
# Copies one environment's database and public/private files from the old Docker
# host (app.lifna.io) into the same environment on a Pod. Run it from a machine
# whose SSH keys reach both servers. Nothing on the old host is changed, so the
# old copy stays as the fallback until DNS is switched.
#
#   scripts/copy-site-from-old-platform.sh --site james-pittam \
#       --old root@46.224.189.45 --pod root@167.233.140.192 [--env main]
#       [--force] [--yes]
set -euo pipefail

site=""
env_slug="main"
old_ssh=""
pod_ssh=""
force=0
assume_yes=0

usage() {
    sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'
    exit "${1:-0}"
}

while [ $# -gt 0 ]; do
    case "$1" in
        --site) site="${2:-}"; shift 2 ;;
        --env) env_slug="${2:-}"; shift 2 ;;
        --old) old_ssh="${2:-}"; shift 2 ;;
        --pod) pod_ssh="${2:-}"; shift 2 ;;
        --force) force=1; shift ;;
        --yes) assume_yes=1; shift ;;
        -h|--help) usage ;;
        *) echo "Unknown option: $1" >&2; usage 1 ;;
    esac
done

if [ -z "$site" ] || [ -z "$old_ssh" ] || [ -z "$pod_ssh" ]; then
    usage 1
fi
for slug in "$site" "$env_slug"; do
    if ! [[ "$slug" =~ ^[a-z0-9][a-z0-9-]*$ ]]; then
        echo "Slugs may only contain lowercase letters, digits and dashes: $slug" >&2
        exit 1
    fi
done

container="lifna-${site}-${env_slug}"
stamp="$(date +%Y%m%d-%H%M%S)"
backup_dir="${LIFNA_COPY_BACKUP_DIR:-$HOME/lifna-site-copies}/${site}-${env_slug}-${stamp}"
mkdir -p "$backup_dir"

log() { printf '\n==> %s\n' "$*"; }

# Same shape as the Pod agent's own backup: drush reads the credentials from
# Drupal's settings, so no database password passes through this script.
in_container() {
    local target="$1"; shift
    # shellcheck disable=SC2029
    ssh "$target" "docker exec -i -u www-data -w /var/www/html -e HOME=/tmp ${container} sh -c $(printf '%q' "$*")"
}

drush_field() {
    in_container "$1" "vendor/bin/drush status --field=$2 2>/dev/null" | tr -d '\r' | tail -n 1
}

log "Checking ${container} on both servers"
for target in "$old_ssh" "$pod_ssh"; do
    # shellcheck disable=SC2029
    running="$(ssh "$target" "docker inspect -f '{{.State.Running}}' ${container}" 2>/dev/null || true)"
    if [ "$running" != "true" ]; then
        echo "${container} is not running on ${target}." >&2
        exit 1
    fi
done

old_root="$(drush_field "$old_ssh" root)"
pod_root="$(drush_field "$pod_ssh" root)"
old_db="$(drush_field "$old_ssh" db-status)"
pod_driver="$(drush_field "$pod_ssh" db-driver)"
old_commit="$(in_container "$old_ssh" 'git rev-parse HEAD 2>/dev/null || true' | tail -n 1)"
pod_commit="$(in_container "$pod_ssh" 'git rev-parse HEAD 2>/dev/null || true' | tail -n 1)"

printf '  old: root=%s db=%s commit=%s\n' "$old_root" "$old_db" "${old_commit:-unknown}"
printf '  pod: root=%s driver=%s commit=%s\n' "$pod_root" "$pod_driver" "${pod_commit:-unknown}"

if [ "$old_db" != "Connected" ] || [ -z "$old_root" ]; then
    echo "Drush can't reach the old site's database, so there is nothing safe to copy." >&2
    exit 1
fi
if [ "$pod_driver" != "mysql" ] || [ -z "$pod_root" ]; then
    echo "The Pod copy isn't using its MariaDB database yet. Check its lifna.settings.php before copying." >&2
    exit 1
fi
if [ "$old_commit" != "$pod_commit" ] && [ "$force" -ne 1 ]; then
    echo "The two copies run different code. Deploy ${old_commit:-the old commit} to the Pod first, or pass --force." >&2
    exit 1
fi

if [ "$assume_yes" -ne 1 ]; then
    printf '\nThis replaces the database and files of %s on %s. Continue? [y/N] ' "$container" "$pod_ssh"
    read -r answer
    case "$answer" in y|Y|yes) ;; *) echo "Stopped."; exit 1 ;; esac
fi

log "Saving the Pod's current database to ${backup_dir}/pod-before.sql.gz"
in_container "$pod_ssh" 'vendor/bin/drush sql:dump 2>/dev/null || true' | gzip > "${backup_dir}/pod-before.sql.gz"

log "Dumping the old database to ${backup_dir}/db.sql.gz"
in_container "$old_ssh" 'set -e; tmp="$(mktemp)"; trap "rm -f \"$tmp\"" EXIT; vendor/bin/drush sql:dump > "$tmp"; test -s "$tmp"; cat "$tmp"' \
    | gzip > "${backup_dir}/db.sql.gz"
if [ "$(gunzip -c "${backup_dir}/db.sql.gz" | head -c 1 | wc -c)" -eq 0 ]; then
    echo "The database dump is empty." >&2
    exit 1
fi

log "Archiving the old files to ${backup_dir}/files.tar.gz"
in_container "$old_ssh" "set -e; mkdir -p '${old_root}/sites/default/files'; tar -czf - -C '${old_root}/sites/default' files" \
    > "${backup_dir}/files.tar.gz"
tar -tzf "${backup_dir}/files.tar.gz" > /dev/null

log "Importing the database on the Pod"
gzip -dc "${backup_dir}/db.sql.gz" | in_container "$pod_ssh" \
    'set -e; tmp="$(mktemp)"; trap "rm -f \"$tmp\"" EXIT; cat > "$tmp"; test -s "$tmp"; vendor/bin/drush sql:drop -y; vendor/bin/drush sql:cli < "$tmp"'

log "Replacing the files on the Pod"
in_container "$pod_ssh" "set -e; sites_default='${pod_root}/sites/default'; tmp=\"\$(mktemp -d)\"; trap 'rm -rf \"\$tmp\"' EXIT; tar -xzf - -C \"\$tmp\"; test -d \"\$tmp/files\"; rm -rf \"\$sites_default/files\"; mv \"\$tmp/files\" \"\$sites_default/files\"" < "${backup_dir}/files.tar.gz"

log "Rebuilding caches on the Pod"
in_container "$pod_ssh" 'vendor/bin/drush updatedb:status 2>/dev/null || true; vendor/bin/drush cache:rebuild'

log "Checking the Pod copy boots"
pod_bootstrap="$(drush_field "$pod_ssh" bootstrap)"
if [ "$pod_bootstrap" != "Successful" ]; then
    echo "Drupal on the Pod did not bootstrap (${pod_bootstrap:-no answer}). Backups are in ${backup_dir}." >&2
    exit 1
fi

cat <<DONE

Copied ${site}/${env_slug} to ${pod_ssh}. Backups are in ${backup_dir}.
Before switching DNS, open the Pod copy directly, for example:
  curl -sk --resolve ${site}.lifna.site:443:${pod_ssh#*@} https://${site}.lifna.site/ | head
Custom domains also need adding to the site on cloud.lifna.io before they will load from the Pod.
DONE
