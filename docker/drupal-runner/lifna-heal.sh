#!/usr/bin/env bash
# Self-heal known Drupal CMS install bugs after Drupal is bootstrapped.
# Idempotent — runs once and writes a sentinel so a restart after install
# doesn't redo the work.
#
# Heals:
#   - system.theme.default / .admin references a contrib theme that the
#     install profile never theme:installed (caresphere, haven, byte, …).
#   - dashboard module enabled but the `welcome` Dashboard config entity
#     (Layout-Builder-based) is missing, breaking /admin/dashboard/welcome.
#   - Canvas 1.3.x image_convert_avif effect points at a non-existent plugin.
#   - Any module referenced by installed config dependencies but not
#     actually enabled (Drupal CMS recipes leave the install in this
#     half-applied state). Surfaces as a series of "The 'X' entity type
#     does not exist." errors in EntityTypeManager — workflow,
#     field_config, and so on — on whichever admin page first loads
#     that config.
set -e

SENTINEL=/var/www/html/.lifna-healed
cd /var/www/html

# Bail if Drupal isn't bootstrapped yet (browser installer not finished).
if ! sudo -u www-data vendor/bin/drush status --field=bootstrap 2>/dev/null | grep -q Successful; then
    exit 0
fi

# Bail if we've already healed this install.
if [ -f "$SENTINEL" ]; then
    exit 0
fi

run_drush() {
    sudo -u www-data vendor/bin/drush "$@"
}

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
# Drupal CMS recipes commonly leave the install in a half-applied state
# where config entities reference modules that never got enabled. Each
# missing module surfaces as a fresh "The 'X' entity type does not exist."
# in EntityTypeManager (workflow, field_config, …) on whichever admin
# page first loads that config.
#
# Rather than chase each one individually, scan ALL installed config for
# dependencies.module entries that aren't currently enabled, then enable
# the lot via the module_installer service in a single transaction. The
# service runs each module's hook_install / config import, so dependent
# config becomes valid at once. Use module_installer (not `drush en`)
# because Drupal 10.3+ promotes hook_config_schema_info_alter additions
# from deprecation to exception inside drush's TypedConfigManager — Drupal
# CMS recipes trip that, and module_installer takes a different path.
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
# Only runs when the image module is actually enabled — otherwise the
# ImageStyle class isn't autoloadable and php:eval throws "Class not
# found" into the log even though the heal continues.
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

# Final cache rebuild + sentinel. If `drush cr` itself trips the
# TypedConfigManager hook_config_schema_info_alter exception (Drupal 10.3+
# strictness, common right after enabling modules whose schema alter adds
# entries), fall back to truncating the cache_* tables directly so the
# next request rebuilds them via the normal request path.
if ! run_drush cr >/dev/null 2>&1; then
    run_drush sql:query "DELETE FROM cachetags; DELETE FROM cache_bootstrap; DELETE FROM cache_config; DELETE FROM cache_container; DELETE FROM cache_data; DELETE FROM cache_default; DELETE FROM cache_discovery; DELETE FROM cache_dynamic_page_cache; DELETE FROM cache_entity; DELETE FROM cache_menu; DELETE FROM cache_render;" >/dev/null 2>&1 || true
    echo "[lifna] drush cr failed (schema-alter strict check); cleared cache tables via SQL fallback."
fi
sudo -u www-data touch "$SENTINEL"
echo "[lifna] Drupal CMS heal complete."
