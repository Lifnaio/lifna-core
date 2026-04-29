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
#   - workflows / content_moderation modules referenced by recipe config
#     but never enabled, surfacing as "The 'workflow' entity type does
#     not exist." in EntityTypeManager when the welcome dashboard or any
#     content_moderation-aware view tries to render.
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

# --- Workflows / content_moderation always enabled when available ---
# Drupal CMS recipes install config that hard-references the `workflow`
# entity type. If the browser installer (or any recipe step) fails partway
# through, the modules stay disabled while the config is already on disk,
# breaking entity loads platform-wide ("The 'workflow' entity type does
# not exist." in EntityTypeManager) — most visibly /admin/dashboard/welcome.
#
# Both modules are tiny core modules; enabling them when not needed is
# idempotent and safe. We always do it when they're available (composer-
# installed) but not yet enabled. This unconditional approach replaces an
# earlier recipe-grep that missed Drupal CMS's `- workflows` list-style
# yaml entries (it only matched key-form `workflows:`).
enabled_list=$(run_drush pm:list --type=module --status=enabled --field=name 2>/dev/null || true)
available_list=$(run_drush pm:list --type=module --field=name 2>/dev/null || true)
to_install=()
for mod in workflows content_moderation; do
    if ! printf '%s\n' "$enabled_list" | grep -qx "$mod"; then
        if printf '%s\n' "$available_list" | grep -qx "$mod"; then
            to_install+=("'$mod'")
        fi
    fi
done
if [ "${#to_install[@]}" -gt 0 ]; then
    # Use module_installer service rather than `drush en`. Drupal 10.3+
    # promotes hook_config_schema_info_alter additions from a deprecation
    # to an exception inside drush's TypedConfigManager validation, which
    # Drupal CMS recipes routinely trip. The module_installer service
    # bypasses that path.
    joined=$(IFS=, ; echo "${to_install[*]}")
    if run_drush php:eval "\Drupal::service('module_installer')->install([$joined]);" 2>&1 | tee -a /var/log/lifna-heal.log >/dev/null; then
        echo "[lifna] Installed missing modules: $joined (workflow entity type was unregistered)."
    else
        echo "[lifna] Could not install $joined — see /var/log/lifna-heal.log for details." >&2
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
