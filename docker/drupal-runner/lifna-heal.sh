#!/usr/bin/env bash
# Self-heal known Drupal CMS install pathologies. Runs on every poll cycle
# (every 15s for the first 30 minutes after container start) — every step
# is idempotent and no-ops once the install is healthy.
#
# Heals (in order):
#   - Orphaned `drupal_cms_installer` reference in core.extension.module:
#     the install profile self-removes after applying recipes but the
#     enabled-modules array sometimes keeps a dangling entry, breaking
#     ANY subsequent module_installer call with "The module
#     drupal_cms_installer does not exist."
#   - system.theme.default / .admin references a contrib theme that the
#     install profile never theme:installed (caresphere, haven, byte, …).
#   - Modules referenced by installed config dependencies but not actually
#     enabled. Surfaces as a series of "The 'X' entity type does not exist."
#     errors in EntityTypeManager (workflow, field_config, …) on whichever
#     admin page first loads that config.
#   - dashboard module enabled but the `welcome` Dashboard config entity
#     (Layout-Builder-based) is missing, breaking /admin/dashboard/welcome.
#   - Canvas 1.3.x image_convert_avif effect points at a non-existent plugin.
#   - CSS/JS preprocessing points pages at missing aggregate files under
#     sites/default/files/css or js, leaving fresh sites unstyled.
#
# Designed to be safe to re-run: the polling loop in entrypoint.sh fires
# this every 15s for 30 minutes. Earlier versions used a sentinel file to
# prevent re-runs, but that strategy assumed install state was stable on
# the first successful pass — Drupal CMS recipes are applied incrementally
# so the config landscape shifts. Without the sentinel, heal catches each
# stage as it lands.
set -e

cd /var/www/html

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
$root = trim($root, "/");
echo $root === "" || $root === "." ? "/var/www/html" : "/var/www/html/" . $root;
' 2>/dev/null || true)"

DRUPAL_DOCROOT="/var/www/html/web"
if [ -n "${COMPOSER_DOCROOT}" ] && [ -f "${COMPOSER_DOCROOT}/index.php" ] && [ -d "${COMPOSER_DOCROOT}/core" ]; then
    DRUPAL_DOCROOT="${COMPOSER_DOCROOT}"
elif [ ! -f "${DRUPAL_DOCROOT}/index.php" ] && [ -f /var/www/html/public_html/index.php ] && [ -d /var/www/html/public_html/core ]; then
    DRUPAL_DOCROOT="/var/www/html/public_html"
elif [ ! -f "${DRUPAL_DOCROOT}/index.php" ] && [ -f /var/www/html/index.php ] && [ -d /var/www/html/core ]; then
    DRUPAL_DOCROOT="/var/www/html"
fi

if [ "${LIFNA_REDIS_ENABLED:-0}" != "1" ] && [ -f "${DRUPAL_DOCROOT}/sites/default/settings.php" ]; then
    export DRUPAL_DOCROOT
    python3 - <<'PY'
import os
from pathlib import Path

path = Path(os.environ["DRUPAL_DOCROOT"]) / "sites/default/settings.php"
lines = path.read_text().splitlines(keepends=True)
updated = []
changed = False

for line in lines:
    stripped = line.lstrip()
    should_disable = (
        ("redis.services.yml" in line and "container_yamls" in line)
        or ("settings.ddev.redis.php" in line and stripped.startswith("include "))
        or ("cache.backend.redis" in line and stripped.startswith("$settings["))
        or ("redis.connection" in line and stripped.startswith("$settings["))
    )

    if should_disable and "LIFNA_DISABLED_IMPORTED_REDIS" not in line:
        updated.append("// LIFNA_DISABLED_IMPORTED_REDIS: " + line)
        changed = True
    else:
        updated.append(line)

if changed:
    path.write_text("".join(updated))
    print("[lifna] Disabled imported Redis settings because Lifna Redis is off.")
PY
fi

# Bail if Drupal isn't bootstrapped yet (browser installer not finished).
if ! sudo -u www-data vendor/bin/drush status --field=bootstrap 2>/dev/null | grep -q Successful; then
    exit 0
fi

run_drush() {
    sudo -u www-data vendor/bin/drush "$@"
}

# Remove the temporary root-to-installer redirect once the admin account has
# been configured. During the Drupal CMS installer, uid 1 is deliberately a
# placeholder and root should keep sending users to /core/install.php.
if [ -f /var/www/html/.lifna-install-pending ]; then
    ADMIN_READY=$(run_drush php:eval "
    \$account = \Drupal::entityTypeManager()->getStorage('user')->load(1);
    echo (\$account && \$account->getAccountName() !== 'placeholder-for-uid-1') ? 1 : 0;
    " 2>/dev/null | tr -d '\r\n ')
    if [ "$ADMIN_READY" = "1" ]; then
        rm -f /var/www/html/.lifna-install-pending
        echo "[lifna] Drupal installer completed; removed installer redirect marker."
    fi
fi

# --- Orphaned drupal_cms_installer reference ---
# Drupal CMS's install profile registers itself as a module during install
# and is supposed to be removed at the end. On crash mid-install it stays
# referenced in core.extension.module, and any later module_installer call
# blows up trying to resolve its missing files. Strip it defensively.
run_drush php:eval "
\$config = \Drupal::configFactory()->getEditable('core.extension');
\$modules = \$config->get('module') ?: [];
if (array_key_exists('drupal_cms_installer', \$modules)) {
    unset(\$modules['drupal_cms_installer']);
    \$config->set('module', \$modules)->save();
    echo '[lifna] Removed orphaned drupal_cms_installer from core.extension.';
}
" 2>/dev/null || true

# --- Disable CSS/JS aggregation for fresh Lifna tenants ---
# Aggregates occasionally get referenced before the generated files exist on
# newly-installed Drupal CMS sites. Source assets are more predictable for MVP
# hosting; customers can re-enable aggregation later if they want.
run_drush php:eval "
\$config = \Drupal::configFactory()->getEditable('system.performance');
\$changed = false;
foreach (['css', 'js'] as \$type) {
    if (\$config->get(\$type . '.preprocess')) {
        \$config->set(\$type . '.preprocess', false);
        \$changed = true;
    }
}
if (\$changed) {
    \$config->save();
    echo '[lifna] Disabled CSS/JS aggregation for predictable asset serving.';
}
" 2>/dev/null || true

# --- Themes referenced by config but not installed ---
for theme_key in default admin; do
    theme_id=$(run_drush config:get system.theme "$theme_key" 2>/dev/null \
        | awk -F": " "/^${theme_key}:/{print \$2}" | tr -d "\"\047")
    if [ -n "$theme_id" ] && [ "$theme_id" != "stark" ]; then
        installed=$(run_drush php:eval "echo \Drupal::service(\"theme_handler\")->themeExists(\"$theme_id\") ? 1 : 0;" 2>/dev/null | tr -d "\r\n ")
        if [ "$installed" != "1" ]; then
            run_drush theme:install "$theme_id" -y >/dev/null 2>&1 \
                && echo "[lifna] Installed missing theme '$theme_id' referenced by system.theme.${theme_key}." \
                || true
        fi
    fi
done

# --- Modules referenced by installed config but not enabled ---
# Scan ALL installed config for dependencies.module entries that aren't
# currently enabled, then enable the lot via the module_installer service
# in a single transaction. The service runs each module's hook_install /
# config import, so dependent config becomes valid at once. Use
# module_installer (not `drush en`) because Drupal 10.3+ promotes
# hook_config_schema_info_alter additions from deprecation to exception
# inside drush's TypedConfigManager — Drupal CMS recipes trip that, and
# module_installer takes a different path.
MISSING_MODULES=$(run_drush php:eval "
\$enabled = array_keys(\Drupal::moduleHandler()->getModuleList());
\$missing = [];
foreach (\Drupal::configFactory()->listAll() as \$name) {
    \$deps = \Drupal::configFactory()->get(\$name)->get('dependencies.module') ?? [];
    foreach (\$deps as \$mod) {
        if (!in_array(\$mod, \$enabled, true) && !in_array(\$mod, \$missing, true)) {
            \$missing[] = \$mod;
        }
    }
}
echo implode(',', \$missing);
" 2>/dev/null | tr -d '\r\n ')

if [ -n "$MISSING_MODULES" ]; then
    echo "[lifna] Detected modules referenced by config but not enabled: $MISSING_MODULES"
    available_list=$(run_drush pm:list --type=module --field=name 2>/dev/null || true)
    to_install=()
    IFS=',' read -ra mods_arr <<< "$MISSING_MODULES"
    for mod in "${mods_arr[@]}"; do
        # Only attempt modules that are actually composer-installed.
        if printf '%s\n' "$available_list" | grep -qx "$mod"; then
            to_install+=("'$mod'")
        else
            echo "[lifna]   ↳ skipping '$mod' (not composer-installed)" >&2
        fi
    done
    if [ "${#to_install[@]}" -gt 0 ]; then
        joined=$(IFS=, ; echo "${to_install[*]}")
        if run_drush php:eval "\Drupal::service('module_installer')->install([$joined]);" 2>&1 | tee -a /var/log/lifna-heal.log >/dev/null; then
            echo "[lifna] Enabled missing modules: $joined"
        else
            echo "[lifna] Could not enable $joined — see /var/log/lifna-heal.log for details." >&2
        fi
    fi
fi

# --- Welcome dashboard config when dashboard module is enabled but config missing ---
if run_drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx dashboard; then
    if ! run_drush config:get dashboard.dashboard.welcome id 2>/dev/null | grep -q welcome; then
        RECIPE_YAML=/var/www/html/recipes/drupal_cms_admin_ui/config/dashboard.dashboard.welcome.yml
        if [ -f "$RECIPE_YAML" ]; then
            cat "$RECIPE_YAML" | run_drush config:set --input-format=yaml dashboard.dashboard.welcome ? - -y >/dev/null 2>&1 \
                && echo "[lifna] Patched missing welcome Dashboard config." \
                || true
        fi
    fi
fi

# --- Canvas image style with broken image_convert_avif plugin ---
if run_drush pm:list --status=enabled --field=name 2>/dev/null | grep -qx image; then
    run_drush php:eval "
    \$style = \Drupal\image\Entity\ImageStyle::load('canvas_parametrized_width');
    if (\$style) {
        \$effects = \$style->get('effects');
        \$changed = false;
        foreach (\$effects as &\$e) {
            if ((\$e['id'] ?? '') === 'image_convert_avif') {
                \$e['id'] = 'image_convert';
                \$changed = true;
            }
        }
        if (\$changed) {
            \$style->set('effects', \$effects);
            \$style->save();
            \$style->flush();
            echo '[lifna] Patched canvas_parametrized_width image style.' . PHP_EOL;
        }
    }
    " 2>/dev/null || true
fi

# Final cache rebuild. Falls back to truncating cache_* tables via SQL when
# `drush cr` trips the TypedConfigManager hook_config_schema_info_alter
# exception (Drupal 10.3+), so the next request rebuilds caches naturally.
# Only deletes from cache tables that actually exist (cache schema differs
# between Drupal versions and install profiles).
if ! run_drush cr >/dev/null 2>&1; then
    run_drush php:eval "
    \$db = \Drupal::database();
    \$schema = \$db->schema();
    \$prefixes = ['cache_', 'cachetags'];
    \$cleared = [];
    foreach (\$schema->findTables('cache%') as \$table) {
        try { \$db->truncate(\$table)->execute(); \$cleared[] = \$table; } catch (\Throwable \$e) {}
    }
    if (\$cleared) echo '[lifna] Cleared cache tables via SQL fallback: ' . implode(', ', \$cleared);
    " 2>&1 | tee -a /var/log/lifna-heal.log >/dev/null || true
fi
