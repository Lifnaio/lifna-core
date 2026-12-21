#!/usr/bin/env bash
set -e

# Which Composer package to scaffold on first boot.
#   drupal/cms                          — Drupal CMS (curated distribution, interactive installer)
#   drupal/recommended-project          — bare Drupal core only
#   centarro/commerce-kickstart-project — Commerce Kickstart (Drupal Commerce on core, recipe installer)
PACKAGE="${LIFNA_DRUPAL_PACKAGE:-drupal/cms}"

# Optional version constraint for the package above. Lifna passes one per
# starter; the fallbacks keep older provisioning code reproducible. We pin
# Drupal CMS to 2.1.x because earlier untracked-version installs left half-
# applied recipe wreckage on tenant sites; a fixed target lets the heal
# script's recovery logic make assumptions about what should be present.
# The pin must be per package: a Drupal CMS constraint applied to core or
# Kickstart names a version that does not exist and create-project fails.
case "${PACKAGE}" in
    drupal/cms) DEFAULT_PACKAGE_VERSION="^2.1.0" ;;
    centarro/commerce-kickstart-project) DEFAULT_PACKAGE_VERSION="^5.2" ;;
    # Drupal 12 needs PHP 8.5 and no stable Drush supports it yet, so an unpinned
    # core project on PHP 8.5 would fail at `composer require drush/drush`.
    drupal/recommended-project) DEFAULT_PACKAGE_VERSION="^11" ;;
    *) DEFAULT_PACKAGE_VERSION="" ;;
esac
PACKAGE_VERSION="${LIFNA_DRUPAL_VERSION-${DEFAULT_PACKAGE_VERSION}}"
PACKAGE_SPEC="${PACKAGE}${PACKAGE_VERSION:+:${PACKAGE_VERSION}}"

# AUTO_INSTALL=1 → run drush site:install with a default profile (skips interactive wizard).
# AUTO_INSTALL=0 → leave the codebase ready and let the user complete the install in the browser.
AUTO_INSTALL="${LIFNA_AUTO_INSTALL:-1}"

SITE_NAME="${LIFNA_SITE_NAME:-Lifna site}"
ADMIN_USER="${LIFNA_ADMIN_USER:-admin}"
ADMIN_PASS="${LIFNA_ADMIN_PASS:-admin}"
ADMIN_EMAIL="${LIFNA_ADMIN_EMAIL:-admin@example.com}"
if [ -n "${LIFNA_INSTALL_PROFILE:-}" ]; then
    INSTALL_PROFILE="${LIFNA_INSTALL_PROFILE}"
elif [ "${PACKAGE}" = "drupal/cms" ]; then
    INSTALL_PROFILE="drupal_cms_installer"
elif [ "${PACKAGE}" = "centarro/commerce-kickstart-project" ]; then
    INSTALL_PROFILE="commerce_kickstart"
else
    INSTALL_PROFILE="standard"
fi

cd /var/www/html

# Composer home/cache must exist on every boot, including preserved git-import volumes.
mkdir -p /var/www/.composer /var/www/.cache
chown -R www-data:www-data /var/www/.composer /var/www/.cache /var/www/html

if [ ! -f composer.json ]; then
    if [ -n "${LIFNA_GIT_URL:-}" ]; then
        # ----- Git import flow -----
        echo "[lifna] First boot — cloning ${LIFNA_GIT_URL}..."
        # Lifna fetches into a read-only mirror outside this container, so no
        # git credentials ever exist here. Public repos can still clone directly.
        CLONE_URL="${LIFNA_GIT_URL}"
        if [ -n "${LIFNA_GIT_MIRROR:-}" ] && [ -f "${LIFNA_GIT_MIRROR}/HEAD" ]; then
            CLONE_URL="${LIFNA_GIT_MIRROR}"
        fi

        BRANCH_ARG=""
        if [ -n "${LIFNA_GIT_BRANCH:-}" ]; then
            BRANCH_ARG="--branch ${LIFNA_GIT_BRANCH}"
        fi

        sudo -u www-data git clone ${BRANCH_ARG} "${CLONE_URL}" /tmp/repo
        sudo -u www-data git -C /tmp/repo remote set-url origin "${LIFNA_GIT_URL}"
        shopt -s dotglob
        mv /tmp/repo/* /tmp/repo/.[!.]* /var/www/html/ 2>/dev/null || true
        rmdir /tmp/repo

        if [ -f composer.json ]; then
            echo "[lifna] Running composer install..."
            sudo -u www-data -E composer install --no-interaction --prefer-dist --working-dir=/var/www/html
        else
            echo "[lifna] No composer.json in repo — skipping composer install."
        fi

        mkdir -p web/sites/default/files /var/www/html/db
        chown -R www-data:www-data /var/www/html
        echo "[lifna] Git import complete. Complete Drupal install or import a database in the browser."
    else
        # ----- New site scaffold flow (Drupal CMS, core or Commerce Kickstart) -----
        echo "[lifna] First boot — scaffolding ${PACKAGE_SPEC}..."
        # Each attempt gets a fresh scratch directory. A restart keeps the
        # container's /tmp, so a reused fixed path left by a failed attempt made
        # every retry die with "Project directory is not empty" and pushed the
        # original composer error out of the logs Lifna shows.
        rm -rf /tmp/drupal /tmp/lifna-scaffold.*
        SCAFFOLD_ROOT="$(mktemp -d /tmp/lifna-scaffold.XXXXXX)"
        chown www-data:www-data "${SCAFFOLD_ROOT}"
        SCAFFOLD_DIR="${SCAFFOLD_ROOT}/project"
        # --no-cache: bypass any stale packagist metadata so we always resolve
        #             against current packagist when no version is pinned.
        # --prefer-dist: skip git history when downloading.
        # --no-install: bin-dir must be normalised before dependencies install.
        # No global stability flag set, so without a pinned version composer
        # picks the highest *stable* match.
        if ! sudo -u www-data -E composer create-project --no-interaction --no-cache --prefer-dist --no-install "${PACKAGE_SPEC}" "${SCAFFOLD_DIR}"; then
            echo "[lifna] ERROR: composer create-project ${PACKAGE_SPEC} failed; see the composer output above."
            rm -rf "${SCAFFOLD_ROOT}"
            exit 1
        fi
        # Lifna, the heal script and exports all call vendor/bin/drush, but
        # Commerce Kickstart sets bin-dir to bin/.
        if [ "$(sudo -u www-data composer config --working-dir="${SCAFFOLD_DIR}" bin-dir 2>/dev/null)" != "vendor/bin" ]; then
            sudo -u www-data composer config --working-dir="${SCAFFOLD_DIR}" bin-dir vendor/bin
            echo "[lifna] Set Composer bin-dir to vendor/bin."
        fi
        # A throwaway cache keeps --no-cache's fresh-metadata behaviour, but
        # Composer's GitDriver refuses to run with caching disabled, and
        # Commerce Kickstart pulls one package from a VCS repository.
        if ! sudo -u www-data -E env COMPOSER_CACHE_DIR="${SCAFFOLD_ROOT}/cache" composer install --no-interaction --prefer-dist --working-dir="${SCAFFOLD_DIR}"; then
            echo "[lifna] ERROR: composer install for ${PACKAGE_SPEC} failed; see the composer output above."
            rm -rf "${SCAFFOLD_ROOT}"
            exit 1
        fi
        shopt -s dotglob
        mv "${SCAFFOLD_DIR}"/* /var/www/html/
        rm -rf "${SCAFFOLD_ROOT}"

        # Drupal CMS and Commerce Kickstart ship drush; only add it if missing
        if [ ! -f vendor/bin/drush ]; then
            sudo -u www-data -E composer require --no-interaction --working-dir=/var/www/html drush/drush
        fi

        mkdir -p web/sites/default/files /var/www/html/db
        chown -R www-data:www-data /var/www/html

        if [ "${AUTO_INSTALL}" = "1" ]; then
            echo "[lifna] Auto-installing with profile '${INSTALL_PROFILE}'..."
            sudo -u www-data -E vendor/bin/drush site:install "${INSTALL_PROFILE}" \
                --db-url="sqlite://localhost//var/www/html/db/drupal.sqlite" \
                --site-name="${SITE_NAME}" \
                --account-name="${ADMIN_USER}" \
                --account-pass="${ADMIN_PASS}" \
                --account-mail="${ADMIN_EMAIL}" \
                -y
            echo "[lifna] Drupal install complete."
        else
            touch /var/www/html/.lifna-install-pending
            echo "[lifna] Codebase ready. Complete the install in your browser."
        fi
    fi
fi

# Older containers cloned with the token embedded in the origin URL. Reset it
# to the plain URL on every boot so it can't linger in .git/config.
if [ -n "${LIFNA_GIT_URL:-}" ] && [ -d /var/www/html/.git ]; then
    sudo -u www-data git -C /var/www/html remote set-url origin "${LIFNA_GIT_URL}" 2>/dev/null || true
    rm -f /var/www/html/.git/FETCH_HEAD
fi

# The block above only runs while composer.json is missing. If the first boot's
# install was interrupted (error, OOM kill, container removed), the restart would
# skip it forever and leave no vendor/ or core, so finish the install here.
if [ -f composer.json ] && [ ! -f vendor/autoload.php ]; then
    echo "[lifna] composer.json present but vendor/autoload.php missing; re-running composer install..."
    chown -R www-data:www-data /var/www/html
    sudo -u www-data -E composer install --no-interaction --prefer-dist --working-dir=/var/www/html
fi

# Re-assert ownership on every boot in case files were touched as root
chown -R www-data:www-data /var/www/html 2>/dev/null || true

COMPOSER_DOCROOT="$(php -r '
$composer = "/var/www/html/composer.json";
if (! is_file($composer)) {
    exit(0);
}
$json = json_decode(file_get_contents($composer), true);
$root = $json["extra"]["drupal-scaffold"]["locations"]["web-root"] ?? "";
if (! is_string($root) || $root === "") {
    exit(0);
}
$root = implode("/", array_filter(explode("/", trim($root, "/")), fn ($part) => $part !== "" && $part !== "."));
echo $root === "" || $root === "." ? "/var/www/html" : "/var/www/html/" . $root;
' 2>/dev/null || true)"

DRUPAL_DOCROOT="/var/www/html/web"
if [ -n "${COMPOSER_DOCROOT}" ] && [ -f "${COMPOSER_DOCROOT}/index.php" ] && [ -d "${COMPOSER_DOCROOT}/core" ]; then
    DRUPAL_DOCROOT="${COMPOSER_DOCROOT}"
    sed -ri "s!/var/www/html/web!${DRUPAL_DOCROOT}!g" /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf
    echo "[lifna] Detected Composer Drupal docroot; Apache will serve ${DRUPAL_DOCROOT}."
elif [ ! -f "${DRUPAL_DOCROOT}/index.php" ] && [ -f /var/www/html/public_html/index.php ] && [ -d /var/www/html/public_html/core ]; then
    DRUPAL_DOCROOT="/var/www/html/public_html"
    sed -ri 's!/var/www/html/web!/var/www/html/public_html!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf
    echo "[lifna] Detected public_html Drupal docroot; Apache will serve /var/www/html/public_html."
elif [ ! -f "${DRUPAL_DOCROOT}/index.php" ] && [ -f /var/www/html/index.php ] && [ -d /var/www/html/core ]; then
    DRUPAL_DOCROOT="/var/www/html"
    sed -ri 's!/var/www/html/web!/var/www/html!g' /etc/apache2/sites-available/000-default.conf /etc/apache2/apache2.conf
    echo "[lifna] Detected legacy root Drupal docroot; Apache will serve /var/www/html."
fi

# lifna.settings.php defaults config_sync_directory to ../config/sync. The
# Drupal installer re-asks for the database unless that directory exists.
if [ -d "${DRUPAL_DOCROOT}/core" ]; then
    mkdir -p "${DRUPAL_DOCROOT}/../config/sync"
    chown www-data:www-data "${DRUPAL_DOCROOT}/../config" "${DRUPAL_DOCROOT}/../config/sync" 2>/dev/null || true
fi

# Docker health checks should only prove Apache can serve this tenant. Drupal
# install/bootstrap state is tracked separately by Lifna's app-level checks.
mkdir -p "${DRUPAL_DOCROOT}"
printf 'ok\n' > "${DRUPAL_DOCROOT}/lifna-healthz"
chown www-data:www-data "${DRUPAL_DOCROOT}/lifna-healthz" 2>/dev/null || true

# The image compiles assertions out for production. Development, preview and
# update environments keep them on so contrib and custom code bugs surface
# before they reach production. An unset type (older containers) stays safe.
ASSERTIONS_INI="/usr/local/etc/php/conf.d/lifna-assertions.ini"
if [ -n "${LIFNA_ENVIRONMENT_TYPE:-}" ] && [ "${LIFNA_ENVIRONMENT_TYPE}" != "production" ]; then
    echo "zend.assertions = 1" > "${ASSERTIONS_INI}"
else
    echo "zend.assertions = -1" > "${ASSERTIONS_INI}"
fi

# New Relic is installed off. Turn it on only for sites that connected it;
# rewriting the file on every boot also turns it off again after a disconnect.
NEWRELIC_INI="/usr/local/etc/php/conf.d/zz-lifna-newrelic.ini"
rm -f "${NEWRELIC_INI}"
if [ -n "${LIFNA_NEW_RELIC_LICENSE_KEY:-}" ] && php -m 2>/dev/null | grep -qi '^newrelic$'; then
    license="$(printf '%s' "${LIFNA_NEW_RELIC_LICENSE_KEY}" | tr -cd 'A-Za-z0-9')"
    appname="$(printf '%s' "${LIFNA_NEW_RELIC_APP_NAME:-Lifna site}" | tr -d '"\\\n')"
    {
        echo "newrelic.enabled = true"
        echo "newrelic.license = \"${license}\""
        echo "newrelic.appname = \"${appname}\""
        echo "newrelic.daemon.start_timeout = \"5s\""
        echo "newrelic.daemon.app_connect_timeout = \"15s\""
    } > "${NEWRELIC_INI}"
    echo "[lifna] New Relic enabled as ${appname}."
fi

# Configure drush with the env's real URL so `drush uli` and friends print
# the live URL instead of "default". Idempotent — refresh on every boot.
if [ -n "${LIFNA_SITE_URL:-}" ] && [ -d /var/www/html ]; then
    sudo -u www-data mkdir -p /var/www/html/drush
    sudo -u www-data tee /var/www/html/drush/drush.yml >/dev/null <<EOF
options:
  uri: '${LIFNA_SITE_URL}'
EOF
fi

# Site-level HTTP controls managed by Lifna. These live in Apache instead of
# Drupal so they also cover installer pages, static files, and broken bootstraps.
ACCESS_CONF="/etc/apache2/conf-available/lifna-site-controls.conf"
{
    echo "# Generated by Lifna on container start."
    echo "RemoteIPHeader X-Forwarded-For"
    echo "RemoteIPTrustedProxy 10.0.0.0/8"
    echo "RemoteIPTrustedProxy 172.16.0.0/12"
    echo "RemoteIPTrustedProxy 192.168.0.0/16"
    # Bunny reaches a Pod on the environment's own hostname (the only one it has a route
    # and certificate for) and sends the visitor's hostname in X-Lifna-Host. Drupal reads
    # X-Forwarded-Host, which Traefik overwrites, so restore it here; trusted_host_patterns
    # still limits it to this site's hosts.
    echo 'SetEnvIf X-Lifna-Host "^([A-Za-z0-9.-]+)$" LIFNA_PUBLIC_HOST=$1'
    echo 'RequestHeader set X-Forwarded-Host "%{LIFNA_PUBLIC_HOST}e" env=LIFNA_PUBLIC_HOST'

    if [ "${LIFNA_HIDE_FROM_SEARCH_ENGINES:-0}" = "1" ]; then
        echo 'Header always set X-Robots-Tag "noindex, nofollow, noarchive"'
    fi

    ALLOW_IPS=""
    if [ -n "${LIFNA_ACCESS_ALLOWED_IPS:-}" ]; then
        for raw_ip in $(echo "${LIFNA_ACCESS_ALLOWED_IPS}" | tr ',' ' '); do
            if printf '%s' "${raw_ip}" | grep -Eq '^[0-9A-Fa-f:.]+(/[0-9]{1,3})?$'; then
                ALLOW_IPS="${ALLOW_IPS} ${raw_ip}"
            fi
        done
    fi

    if [ -n "${ALLOW_IPS}" ]; then
        echo "<Directory \"${DRUPAL_DOCROOT}\">"
        echo '  <RequireAny>'
        echo '    Require local'
        echo "    Require ip${ALLOW_IPS}"
        echo '  </RequireAny>'
        echo '</Directory>'
    fi
} > "${ACCESS_CONF}"
a2enconf lifna-site-controls >/dev/null 2>&1 || true

# Ensure settings.php exists with a SQLite config so drush can bootstrap
# even before the user has completed the web installer (needed for sync-into-empty-env).
if [ -f "${DRUPAL_DOCROOT}/sites/default/default.settings.php" ]; then
    sudo -u www-data env "DRUPAL_DOCROOT=${DRUPAL_DOCROOT}" "LIFNA_SITE_URL=${LIFNA_SITE_URL:-}" bash -c '
        settings_dir="${DRUPAL_DOCROOT}/sites/default"
        settings_file="${settings_dir}/settings.php"

        if [ ! -f "${settings_file}" ]; then
            cp "${settings_dir}/default.settings.php" "${settings_file}"
            chmod 644 "${settings_file}"
        fi
        chmod u+w "${settings_file}"
        if ! grep -q "LIFNA_SQLITE_BLOCK" "${settings_file}"; then
            mkdir -p /var/www/html/db
            HASH_SALT=$(openssl rand -hex 32)
            DOMAIN_PATTERN=""
            if [ -n "${LIFNA_SITE_URL:-}" ]; then
                DOMAIN_HOST="${LIFNA_SITE_URL#*://}"
                DOMAIN_HOST="${DOMAIN_HOST%%/*}"
                DOMAIN_HOST="${DOMAIN_HOST%%:*}"
                DOMAIN_PATTERN="${DOMAIN_HOST//./\\\\.}"
            fi
            if [ -z "$DOMAIN_PATTERN" ]; then
                DOMAIN_PATTERN=".*\\\\.lifna\\\\.io"
            fi
            cat >> "${settings_file}" <<EOF

// LIFNA_SQLITE_BLOCK
\$databases["default"]["default"] = [
  "driver"    => "sqlite",
  "database"  => "/var/www/html/db/drupal.sqlite",
  "namespace" => "Drupal\\\\sqlite\\\\Driver\\\\Database\\\\sqlite",
  "autoload"  => "core/modules/sqlite/src/Driver/Database/sqlite/",
];
\$settings["hash_salt"] = "$HASH_SALT";
\$settings["trusted_host_patterns"] = ["^${DOMAIN_PATTERN}$", "^localhost$"];
EOF
            echo "[lifna] SQLite settings appended to settings.php."
        fi
        # Keep the managed loader last so imported or bootstrap database settings
        # cannot override the Lifna-managed MariaDB connection on restart.
        sed -i "/^\/\/ LIFNA_SETTINGS_INCLUDE$/,/^}$/d" "${settings_file}"
        cat >> "${settings_file}" <<'EOF'

// LIFNA_SETTINGS_INCLUDE
if (file_exists(__DIR__ . "/lifna.settings.php")) {
    include __DIR__ . "/lifna.settings.php";
}
EOF
        echo "[lifna] lifna.settings.php loader placed last."
    '
fi

# When Drupal CMS is scaffolded but not fully installed, `/` can render a bare
# login form because the profile has created placeholder user tables. Make the
# tenant root land on the styled installer until the user completes setup.
if [ -f /var/www/html/.lifna-install-pending ] && [ -f "${DRUPAL_DOCROOT}/.htaccess" ]; then
    if ! grep -q "LIFNA_INSTALLER_REDIRECT" "${DRUPAL_DOCROOT}/.htaccess"; then
        sudo -u www-data env "DRUPAL_DOCROOT=${DRUPAL_DOCROOT}" bash -c 'python3 - <<'"'"'PY'"'"'
import os
from pathlib import Path

path = Path(os.environ["DRUPAL_DOCROOT"]) / ".htaccess"
text = path.read_text()
block = """\n# LIFNA_INSTALLER_REDIRECT\nRewriteCond %{DOCUMENT_ROOT}/../.lifna-install-pending -f\nRewriteCond %{REQUEST_URI} ^/$ [OR]\nRewriteCond %{REQUEST_URI} ^/user/login/?$\nRewriteRule ^ https://%{HTTP_HOST}/core/install.php [R=302,L]\n"""
needle = "RewriteEngine on\n"
if needle in text:
    text = text.replace(needle, needle + block, 1)
else:
    text = block + "\n" + text
path.write_text(text)
PY'
    fi
fi

# Drupal CMS applies recipes incrementally, so pending installs need repeated
# repair passes. Established sites only need the startup pass: recurring heal
# also rebuilds caches, creating CPU and memory pressure across idle tenants.
if [ -f /var/www/html/vendor/bin/drush ] && [ -f "${DRUPAL_DOCROOT}/sites/default/settings.php" ]; then
    # A Pod replacing only this runner leaves a marker: the repair pass installs modules and
    # writes config, which must not happen while the switch can still roll back. The Pod removes
    # the marker when it finishes; one older than an hour is a leftover and is ignored.
    if [ -n "$(find /var/www/html -maxdepth 1 -name .lifna-runner-refresh -mmin -60 2>/dev/null)" ]; then
        echo "[lifna] Runner refresh in progress; skipping the startup repair pass."
    else
        /usr/local/bin/lifna-heal --force || true
    fi

    (
        passes=0
        while [ -f /var/www/html/.lifna-install-pending ]; do
            /usr/local/bin/lifna-heal >> /var/log/lifna-heal.log 2>&1 || true
            [ -f /var/www/html/.lifna-install-pending ] || break
            passes=$((passes + 1))
            if [ "$passes" -le 120 ]; then
                sleep 15
            else
                # Slow/manual installs still need retries after the initial window.
                sleep 60
            fi
        done
        # Lifna's health check can clear the marker before the loop's next pass,
        # and the loop skips repairs while the installer runs. Without this pass
        # a fresh site keeps CSS/JS aggregation on until its next restart.
        if [ "$passes" -gt 0 ]; then
            /usr/local/bin/lifna-heal --force >> /var/log/lifna-heal.log 2>&1 || true
        fi
    ) &
fi

exec "$@"
