# Lifna session notes — 2026-04-29 (updated late afternoon)

Continuity doc for picking up where we left off. Covers the UI polish round, the Drupal CMS install crisis + fix, the post-install polish (Solr visibility, storage auto-refresh, usage charts), durable workflow lessons, and outstanding follow-ups.

---

## What landed

### UI polish round (Phase A → E)

A premium-SaaS-quality refactor of the authenticated UI on top of the components shipped the day before. Eight commits, all green against `ddev artisan test` (117 passing, 293 assertions).

| Commit | What it did |
|---|---|
| `7360de4` | New foundational components: `x-status-dot`, `x-toast`, `x-code-log-viewer`, `x-action-toolbar`. Layout's flash rendering switched to `x-toast`. |
| `7e770ce` | Environment page transformation: live deploy status bar (purple-gradient strip with state label, step text, progress bar, elapsed time, View logs link); action hierarchy via `x-action-toolbar` (primary `Deploy now` with loading state, secondary `Open site` + `Deployments`, tertiary group for cache/cron/db-console/shell/backups/env-vars); activity-item polish (group by Just now / Today / Earlier, step text on running rows); right sidebar gains `Health` card with confidence signals (`Daily backups active`, `No failed deploys in 24h`, `Auto security updates enabled`) plus `Last error` block. |
| `31b883c` | Promote-to-production stub: `POST /sites/{slug}/environments/{envSlug}/promote` records a `promote` Action with metadata. Site overview rebuilt as PRODUCTION (prominent purple-bordered card) / TEST / PREVIEW (count `n/m`, create-preview disclosure). Each env row gets Manage / Open / Deploy / Promote-to-production with confirmation modal. 4 Pest tests cover the route. |
| `f2f5411` | Modal polish: env vars page (scope badges, reveal toggle, code example panel), DB console (red-bordered prod warning, kbd-styled keyboard hint, dark result panel), shell modal (quick-command toolbar: drush cr / drush status / drush updb -y / composer install), Drupal logs (`x-code-log-viewer` with copy/download/error highlight), backups (modern table, restore confirm modal). |
| `67f44ca` | Dashboard rich stats grid (Sites / Failed deploys 24h / Security updates / Open tickets / Projected MRR for agency-admin); shared `_site_card` partial used by dashboard + sites/index with usage % bar, billing badge, last deploy, env count. Admin dashboard gets 6 stat cards + Recent sites / Open tickets / Failed deploys / Discount queue list cards. |
| `c038acf` | Empty state CTAs (deployments → Go to production); accessibility polish on confirm/feature modals (`role=dialog`, `aria-modal`, `aria-labelledby`, click-outside-to-close, Escape close, focus management). |
| `0c41f58` | **Flicker fix**: replaced full-page reloads (every 2s while deploying) with AJAX polling on `actions.json`. New `x-live-action-strip` polls in place; performs ONE reload when action completes. Indeterminate purple shimmer fades in when progress hasn't moved for >3s. |
| `48d6949` | De-duplicate live action between strip and activity feed: `excludeActionId` prop on `x-activity-feed` filters out whatever's in the strip; `x-activity-item` drops its inline progress bar entirely (the strip is now the single source of truth). |

### Drupal CMS install crisis (sequence of fixes)

Three tenant sites in a row crashed mid-install with cascading EntityTypeManager errors. Each commit narrowed the root cause:

| Commit | What it did |
|---|---|
| `a56e02e` | First-pass heal: enable `workflows` + `content_moderation` if recipe yaml mentioned them. **Didn't trigger** because the grep matched key form (`workflows:`) but Drupal CMS recipes use list form (`- workflows`). |
| `5ba5e6d` | Drop the recipe-detection gate; always enable both modules when available. Switched from `drush en` to `module_installer->install()` to bypass Drupal 10.3+ TypedConfigManager schema strictness. |
| `0404af9` | Final cache rebuild gets a SQL fallback when `drush cr` itself trips the schema-alter exception. |
| `04954cf` | Generalize: scan all installed config for `dependencies.module` entries that aren't enabled, enable the difference in one transaction. Catches workflow / field_config / image / etc. without per-name special cases. |
| `4c2043d` | Add `LIFNA_DRUPAL_VERSION` env var; force `--no-cache` on `composer create-project` so we always resolve current packagist. |
| `70947d7` | Gate the Canvas image-style heal on the `image` module being enabled (otherwise php:eval throws "Class not found" into the log). |
| `1fe598f` | **The actual root cause**: PHP `max_execution_time = 120` killed Drupal CMS 2.x's recipe applier midway. Bumped to 600 + Apache `Timeout 600`. Pinned `LIFNA_DRUPAL_VERSION=^2.1.0` so heal can assume a stable target. Heal redesigned: drop the sentinel (run on every poll cycle, idempotent at every step), add early `drupal_cms_installer` orphan cleanup, schema-aware cache-table truncate. **First fresh install after this rebuild succeeded.** |

### Post-install polish + metrics

After Drupal CMS installs were stable, three small commits cleaned up loose ends and added a metrics page:

| Commit | What it did |
|---|---|
| `98e4b8a` | Activity feed default title `Recent activity` → `Activity` (tighter; "Recent" was implicit). |
| `eb0b08b` | **Untrack `docker/traefik/dynamic/lifna-routes.yml`** — that file is regenerated by `TraefikRouter::regenerate()` from sites/environments DB state on every provision/destroy. Tracking it caused a self-inflicted outage (a `git restore` dropped a tenant's route mid-debug). Now gitignored; production deploys pick it up via on-the-fly regen. |
| `d101bc4` | Untrack `bootstrap/cache/{packages,services}.php` — Laravel's package-discovery cache, regenerated on every `composer install`. Standard upstream Laravel never tracks these; ours did from the initial commit. |
| `b52854c` | **Storage card auto-refreshes on page load** via AJAX (no full page reload). Manual Refresh button stays as a no-reload override with a spinner state. Fixes the "Measured 6 minutes ago" stale feel. |
| `cb86b24` | **Solr index size now measured + shown** on the storage card (under the bar, not a quota segment — Solr is a £8/mo addon and shouldn't tick up the customer's quota meter). Redis still not measured; it's a write-through cache with effectively zero host disk. |
| `f02074f` | **New site usage page** at `/sites/{slug}/usage` with 5-card stat row + storage growth area chart + deploy frequency bar chart. Backed by a new `usage_snapshots` table (one row per site per day, written by the existing hourly `lifna:collect-usage` schedule). Chart.js via CDN. Period selector for 7/30/60/90 days. Sidebar nav gets a Usage entry between Deployments and Security updates. |

---

## Durable workflow lessons

### 1. Tenant runner image rebuild dance

Changes to `docker/drupal-runner/{Dockerfile,entrypoint.sh,lifna-heal.sh}` need **both** of these to take effect on a tenant:

1. Rebuild the image:
   ```
   ddev exec bash docker/drupal-runner/build.sh
   ```
   Verify: `ddev exec docker images lifna/drupal-runner` — CREATED column should show "X seconds ago". If a `COPY` layer was cached and the new file didn't land, force `--no-cache`.

2. **Recreate the tenant container** — existing containers keep whatever image they were spawned from. Easiest: delete the site in the Lifna UI and create a fresh one.

Forgetting step 2 burns hours. Symptom is "the new heal logic isn't running" — diagnose with:
```
docker exec lifna-<slug>-main grep -c '<unique-string-from-new-heal>' /usr/local/bin/lifna-heal
```
Returns `0` ⇒ container has the old script baked in.

### 2. Drupal CMS install is fragile under tight timeouts

Drupal CMS 2.x's browser installer applies 15+ recipes via Drupal's batch API. On slower hosts a single recipe step can hold an HTTP request for several minutes. The default PHP `max_execution_time = 120` and Apache `Timeout 60` killed it midway. Wreckage: install profile module gets removed but its `core.extension` reference lingers, every subsequent `module_installer` call blows up trying to resolve the orphaned module, ~200 modules' worth of config can't be repaired piecemeal.

**Diagnostic for a stuck tenant**:
```
docker exec <container> drush pm:list --status=enabled --field=name | wc -l
```
Under ~50 = install never completed; site is functionally unrecoverable; delete and recreate. A healthy fresh Drupal CMS site has 80+ enabled modules.

### 3. Heal script design

Idempotent at every step. Polling loop in `entrypoint.sh` runs heal every 15s for 30 minutes. **No sentinel** — recipes apply incrementally so the config landscape shifts; a fire-once strategy froze heal at the first pass and missed later waves.

Steps in current order (`docker/drupal-runner/lifna-heal.sh`):
1. Strip orphaned `drupal_cms_installer` from `core.extension.module`.
2. Install missing themes referenced by `system.theme.{default,admin}`.
3. Enable any module mentioned in installed config's `dependencies.module` that isn't currently enabled.
4. Patch missing welcome dashboard config from the recipe yaml (when `dashboard` module is enabled).
5. Patch the Canvas `image_convert_avif` → `image_convert` effect (when `image` module is enabled).
6. `drush cr`, with a schema-aware SQL cache truncate fallback when `drush cr` trips the TypedConfigManager exception.

Every step uses `module_installer->install()` (not `drush en`) to bypass Drupal 10.3+ TypedConfigManager schema strictness that Drupal CMS recipes routinely trip.

---

## Debug recipes (saved for future sessions)

### Verify a tenant container has the latest heal

```
docker exec <container> grep -c 'orphaned drupal_cms_installer' /usr/local/bin/lifna-heal
```
`1` = latest. `0` = old image, container needs recreate.

### Inspect heal activity on a tenant

```
docker exec -u www-data <container> cat /var/log/lifna-heal.log
```
A healthy install run shows nothing-of-note (heal had nothing to fix). A recovery run shows lines like `[lifna] Removed orphaned drupal_cms_installer ...` and `[lifna] Enabled missing modules: ...`.

### Manual unblock for a partially-installed Drupal CMS tenant

If heal isn't firing fast enough and you need the site working *now*:

```
# 1. Strip the orphaned installer reference
docker exec -u www-data <container> drush php:eval "\$c = \Drupal::configFactory()->getEditable('core.extension'); \$m = \$c->get('module') ?: []; unset(\$m['drupal_cms_installer']); \$c->set('module', \$m)->save();"

# 2. Enable workflows + content_moderation directly
docker exec -u www-data <container> drush php:eval "\Drupal::service('module_installer')->install(['workflows','content_moderation']);"

# 3. Cache rebuild
docker exec -u www-data <container> drush cr
```

If `drush cr` errors with the schema-alter exception:
```
docker exec -u www-data <container> drush php:eval "\$db = \Drupal::database(); foreach (\$db->schema()->findTables('cache%') as \$t) { try { \$db->truncate(\$t)->execute(); } catch (\Throwable \$e) {} }"
```

### Apply a Drupal CMS recipe by hand (when a fresh install partially completed)

```
docker exec -u www-data <container> drush recipe /var/www/html/recipes/drupal_cms_starter
docker exec -u www-data <container> drush recipe /var/www/html/recipes/drupal_cms_admin_ui
docker exec -u www-data <container> drush cr
```

Apply `drupal_cms_starter` first — other recipes assume it's already applied. If a recipe errors with "config X exists already and does not match", the install is too far gone to patch incrementally; delete the site and start fresh.

---

## Open threads

In rough priority order.

### High-leverage / customer-blocking

- **Promote-to-production is a stub**. `EnvironmentController::promoteToProduction` records a `promote` Action with source/target metadata and marks it succeeded — no Git merge, no actual deploy. The UI flow (confirm modal, button, activity feed entry) all works. Wire the real Git merge + queued deploy before customers can click that button. 4 Pest tests in `tests/Feature/PromoteToProductionTest.php` cover the existing route shape.
- **Browser-test the UI polish round end-to-end**. Tests pass and Blade compiles, but I never sat in front of a real provisioning flow with the new live-action strip + activity feed wired up. Before customers see this, walk through: site provisioning (live strip rendering), env deploy (activity feed updating without flicker), promote-to-prod modal, env var reveal toggle, db-console prod warning, restore-backup confirm, shell quick-command buttons.
- **Sync flow MariaDB path**. `SyncService` still uses SQLite-only dump/restore. After the MariaDB tier landed, sync between MariaDB envs has never been exercised end-to-end.

### Worth doing soon

- **Email relay end-to-end test against a real provider**. We have platform-relay + custom-SMTP modes wired through `SiteSettingsGenerator` but never sent a real email through either path on a deployed Hetzner box.
- **`docs/SESSION-NOTES.md` (this file) probably wants splitting** once it grows. The "Drupal CMS troubleshooting" section is durable reference material that should move to a dedicated `docs/DRUPAL-CMS-TROUBLESHOOTING.md`. Session-notes is for transient continuity.
- **Heal log will grow** on long-lived tenants since the polling loop runs for 30 minutes after every container restart. Probably fine in practice, but worth a `logrotate` config someday.
- **Pin Drupal CMS version forward path**. Currently pinned to `^2.1.0`. When Drupal CMS 2.2 lands and we want to track it, override `LIFNA_DRUPAL_VERSION` per-tenant first, run a fresh-install smoke test, then bump the default in `entrypoint.sh`.

### Backlog / nice-to-have

- **Phase 2 of metrics: visitor + bandwidth tracking**. Schema is ready (`visits` and `bandwidth_bytes` columns on `usage_snapshots`); needs a job that reads `/var/log/apache2/access.log` from each tenant container daily, aggregates with bot filtering, writes to the snapshot. Then add a third chart on the usage page. Estimated 3-4 hours.
- **Solr persistent volume**. Sidecar runs without `-v` so the index is rebuilt on every container recreate. We measure index size now (in `usage_snapshots.solr_size_bytes`) but the data is technically ephemeral. One-line provisioning fix in `RealSiteProvisioningService::ensureSidecars` if you want durability.
- **Usage page: per-environment storage breakdown**. The aggregate is on the chart; add a small table or stacked bar showing each env's contribution. Useful when one preview blows up the quota.
- **Instant-demo onboarding URL** (`*.lifna.io`). Idea was to let prospects spin up a throwaway Drupal CMS site without signing up first. Never built.
- **Per-step deploy progress messages**. The live-action strip shows whatever's in `action.message`; today that's set by `Action::progress(pct, msg)` from the deploy job, but the messages are coarse-grained ("composer install", "drush updb"). Hooking finer progress into `RealSiteProvisioningService::createEnvironment` would give the live strip something to update every few seconds during the slow phases.
- **Action log retention**. Old `Action` rows accumulate forever in the DB. No prune job today. Same for `usage_snapshots` — append-only, will grow ~365 rows/site/year, fine for a while but worth a 12-month retention sweep eventually.

---

## Quick orientation for a fresh session

If you're picking this up cold:

1. Read `CLAUDE.md` for stack/conventions.
2. Read this file for current state + open threads.
3. Run `git log --oneline -20` to see what landed recently.
4. Run `ddev artisan test` to confirm nothing's broken (should be 117 passing).
5. If tenant-side issue: check container logs first (`docker logs lifna-<slug>-main`), then `cat /var/log/lifna-heal.log`, then verify image freshness with the `grep -c` recipe above.
6. If frontend issue: hard-refresh the browser to drop cached JS/CSS, then check devtools console for the live-action-strip polling errors.
