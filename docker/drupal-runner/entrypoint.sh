#!/usr/bin/env bash
set -e

# Which Composer package to scaffold on first boot.
#   drupal/cms                  — Drupal CMS (curated distribution, interactive installer)
#   drupal/recommended-project  — bare Drupal core only
PACKAGE="${LIFNA_DRUPAL_PACKAGE:-drupal/cms}"

# AUTO_INSTALL=1 → run drush site:install with a default profile (skips interactive wizard).
# AUTO_INSTALL=0 → leave the codebase ready and let the user complete the install in the browser.
AUTO_INSTALL="${LIFNA_AUTO_INSTALL:-0}"

SITE_NAME="${LIFNA_SITE_NAME:-Lifna site}"
ADMIN_USER="${LIFNA_ADMIN_USER:-admin}"
ADMIN_PASS="${LIFNA_ADMIN_PASS:-admin}"
ADMIN_EMAIL="${LIFNA_ADMIN_EMAIL:-admin@example.com}"
INSTALL_PROFILE="${LIFNA_INSTALL_PROFILE:-standard}"

cd /var/www/html

if [ ! -f composer.json ]; then
    mkdir -p /var/www/.composer /var/www/.cache
    chown -R www-data:www-data /var/www/.composer /var/www/.cache /var/www/html

    if [ -n "${LIFNA_GIT_URL:-}" ]; then
        # ----- Git import flow -----
        echo "[lifna] First boot — cloning ${LIFNA_GIT_URL}..."
        CLONE_URL="${LIFNA_GIT_URL}"
        if [ -n "${LIFNA_GIT_TOKEN:-}" ]; then
            # Inject token for HTTPS URLs (works for both GitHub PATs and GitLab tokens)
            CLONE_URL=$(echo "${LIFNA_GIT_URL}" | sed -E "s|^https://|https://oauth2:${LIFNA_GIT_TOKEN}@|")
        fi

        BRANCH_ARG=""
        if [ -n "${LIFNA_GIT_BRANCH:-}" ]; then
            BRANCH_ARG="--branch ${LIFNA_GIT_BRANCH}"
        fi

        sudo -u www-data git clone ${BRANCH_ARG} "${CLONE_URL}" /tmp/repo
        shopt -s dotglob
        mv /tmp/repo/* /tmp/repo/.[!.]* /var/www/html/ 2>/dev/null || true
        rmdir /tmp/repo

        if [ -f composer.json ]; then
            echo "[lifna] Running composer install..."
            sudo -u www-data -E composer install --no-interaction --no-dev --prefer-dist --working-dir=/var/www/html
        else
            echo "[lifna] No composer.json in repo — skipping composer install."
        fi

        mkdir -p web/sites/default/files /var/www/html/db
        chown -R www-data:www-data /var/www/html
        echo "[lifna] Git import complete. Complete Drupal install or import a database in the browser."
    else
        # ----- New Drupal CMS scaffold flow -----
        echo "[lifna] First boot — scaffolding ${PACKAGE}..."
        sudo -u www-data -E composer create-project --no-interaction "${PACKAGE}" /tmp/drupal
        shopt -s dotglob
        mv /tmp/drupal/* /var/www/html/
        rmdir /tmp/drupal

        # drupal/cms ships drush; only add it if missing
        if [ ! -f vendor/bin/drush ]; then
            sudo -u www-data -E composer require --no-interaction --working-dir=/var/www/html drush/drush
        fi

        mkdir -p web/sites/default/files /var/www/html/db
        chown -R www-data:www-data /var/www/html

        if [ "${AUTO_INSTALL}" = "1" ]; then
            echo "[lifna] Auto-installing with profile '${INSTALL_PROFILE}'..."
            sudo -u www-data -E php vendor/bin/drush site:install "${INSTALL_PROFILE}" \
                --db-url="sqlite://localhost//var/www/html/db/drupal.sqlite" \
                --site-name="${SITE_NAME}" \
                --account-name="${ADMIN_USER}" \
                --account-pass="${ADMIN_PASS}" \
                --account-mail="${ADMIN_EMAIL}" \
                -y
            echo "[lifna] Drupal install complete."
        else
            echo "[lifna] Codebase ready. Complete the install in your browser."
        fi
    fi
fi

# Re-assert ownership on every boot in case files were touched as root
chown -R www-data:www-data /var/www/html 2>/dev/null || true

# Ensure settings.php exists with a SQLite config so drush can bootstrap
# even before the user has completed the web installer (needed for sync-into-empty-env).
if [ -f /var/www/html/web/sites/default/default.settings.php ]; then
    sudo -u www-data bash -c '
        cd /var/www/html
        if [ ! -f web/sites/default/settings.php ]; then
            cp web/sites/default/default.settings.php web/sites/default/settings.php
            chmod 644 web/sites/default/settings.php
        fi
        if ! grep -q "LIFNA_SQLITE_BLOCK" web/sites/default/settings.php; then
            mkdir -p /var/www/html/db
            HASH_SALT=$(openssl rand -hex 32)
            cat >> web/sites/default/settings.php <<EOF

// LIFNA_SQLITE_BLOCK
\$databases["default"]["default"] = [
  "driver"    => "sqlite",
  "database"  => "/var/www/html/db/drupal.sqlite",
  "namespace" => "Drupal\\\\sqlite\\\\Driver\\\\Database\\\\sqlite",
  "autoload"  => "core/modules/sqlite/src/Driver/Database/sqlite/",
];
\$settings["hash_salt"] = "$HASH_SALT";
\$settings["trusted_host_patterns"] = ["^.*\\\\.lifna\\\\.test$", "^lifna\\\\.test$", "^localhost$"];
EOF
            echo "[lifna] SQLite settings appended to settings.php."
        fi
    '
fi

# Workaround: Drupal CMS Canvas 1.3.x ships an image style effect (`image_convert_avif`)
# whose plugin class is not present in this canvas release, so derivatives 404.
# If we detect the broken plugin id in the canvas_parametrized_width image style,
# revert it to the standard `image_convert` effect. Idempotent.
# https://www.drupal.org/project/canvas/
if [ -f /var/www/html/vendor/bin/drush ] && [ -f /var/www/html/web/sites/default/settings.php ]; then
    sudo -u www-data bash -c '
cd /var/www/html
if vendor/bin/drush status --field=bootstrap 2>/dev/null | grep -q Successful; then
    vendor/bin/drush php:eval "
\$style = \Drupal\image\Entity\ImageStyle::load(\"canvas_parametrized_width\");
if (\$style) {
    \$effects = \$style->get(\"effects\");
    \$changed = false;
    foreach (\$effects as &\$e) {
        if ((\$e[\"id\"] ?? \"\") === \"image_convert_avif\") {
            \$e[\"id\"] = \"image_convert\";
            \$changed = true;
        }
    }
    if (\$changed) {
        \$style->set(\"effects\", \$effects);
        \$style->save();
        \$style->flush();
        echo \"[lifna] Patched canvas_parametrized_width image style.\n\";
    }
}
" 2>/dev/null || true
fi
' || true
fi

exec "$@"
