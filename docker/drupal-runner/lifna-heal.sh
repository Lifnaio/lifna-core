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

# Final cache rebuild + sentinel.
run_drush cr >/dev/null 2>&1 || true
sudo -u www-data touch "$SENTINEL"
echo "[lifna] Drupal CMS heal complete."
