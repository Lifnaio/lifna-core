# Emergency PHP security rollout

PHP in Lifna comes from three places, and none of them updates the others:

| Where | PHP comes from | How it gets a fix |
| --- | --- | --- |
| Tenant sites on Pods | The Drupal runner image (`ghcr.io/lifnaio/drupal-runner:8.3/8.4/8.5`), built on the official `php:X.Y-apache` image | Publish new runner images, pin them by digest on Core, recreate environments |
| Tenant sites on the Hetzner host | The same runner, built locally as `lifna/drupal-runner:X.Y` | Rebuild on the host, recreate environments |
| Core on Laravel Cloud | Laravel Cloud's PHP runtime | Laravel Cloud patches it, or a redeploy picks up their new base image |
| Core on the Hetzner host | Ubuntu 24.04's `php8.3-fpm` packages | Ubuntu's backported fix via apt, then restart `php8.3-fpm` and the queue workers |

The Pod's `unattended-upgrades` and 04:00 restart only patch Ubuntu on the host. A reboot restarts tenant containers on the image they already had. Distribution packages carry backported fixes, so on Ubuntu check the package revision against the Ubuntu security notice, not `php -v`.

Before you start, read the PHP advisory for the fixed versions (php.net news) and check recent backups.

## Tenant sites on Pods

1. **Publish Drupal runner images** checks the official `php:X.Y-apache` images every hour (at :09). When one carries a newer PHP than our runner, it rebuilds, checks the PHP versions, pushes, and opens a GitHub issue assigned to the maintainer with the digest-pinned references. To publish sooner, run it from the Actions tab with `minimum_php` set to the fixed versions, for example `8.3.31 8.4.20 8.5.6`; it fails instead of publishing if an upstream image is still old.
2. Core pins each runner tag to the digest it points at on ghcr.io when it sends an environment to a Pod. A rollout looks every tag up afresh when it starts and holds those digests until it ends, so every environment gets the same build even if a newer one is published halfway through. If a digest can't be looked up, the rollout stops before touching anything. `LIFNA_RUNNER_IMAGE_8_X` set to an `…@sha256:…` reference overrides this and holds that version until you remove it.
3. Roll out, starting with a non-production canary:

   ```bash
   php artisan lifna:refresh-runner-containers            # lists what is not verified to run the current runner; changes nothing
   php artisan lifna:refresh-runner-containers --recreate --canary=SITE_SLUG/ENV_SLUG --minimum-php="8.3.31 8.4.20 8.5.6"
   ```

   `--minimum-php` (or `LIFNA_RUNNER_MINIMUM_PHP`) makes every Pod check that the new runner really runs at least that PHP before it switches. A digest proves which image a Pod runs, not that the image is patched.

   The canary goes first. If its update fails or is rolled back, or if it was already current but isn't healthy, nothing else is touched. The rest follow one at a time, environments that aren't production before production ones. The rollout stops at the first environment whose update fails or is rolled back. `--continue-on-failure` goes on past those, but nothing goes past a failed rollback or a recovery that is still pending. The command exits non-zero if any update failed, and the summary counts every environment it checked, the canary included. Previews that a Pilot security run is still building or testing are skipped.

   **Nightly:** the same rollout runs every night at `LIFNA_RUNNER_ROLLOUT_AT` (03:30 by default) and does nothing when every environment is already current. Set `LIFNA_RUNNER_AUTO_ROLLOUT=false` to turn it off. `LIFNA_RUNNER_ROLLOUT_CANARY=SITE_SLUG/ENV_SLUG` is optional and puts that environment first. If anything fails, admins get an email and the rest wait for the next run.

   **Critical fix:** press **Roll out now** under Admin → Servers once the new images are published. It forgets the cached digests, so the build that just landed is used, and starts the same rollout within a minute instead of waiting for the night. The card there shows the last rollout's result.

### How a Pod replaces a runner

Each environment is updated with the Pod operation `environment.refresh-runner@1`. It replaces only the runner container: Redis, MariaDB, Meilisearch, the router, git, DNS and Drupal's dependencies are not touched. The full state machine is in the lifna-pod README under *Runner refresh*. In short:

1. **Preflight, site untouched.** The Pod pulls the pinned image, checks its digest and platform, runs `php` from it in an isolated throwaway container (no volume, variables or network) to check the version, checks the running container still looks the way Lifna created it, and checks the site is healthy now. Any failure is `preflight_failed`, and the site keeps serving on its old runner.
2. **Switch.** The replacement is created but not started, the original is stopped and kept under a `…--prev-<id>` name, and the replacement takes the environment's name and starts. Nothing in the switch needs the registry. The site is down from the stop until the new runner answers, usually seconds.
3. **Checks.** The new runner must run the pinned image and expected PHP, pass Docker's health check, serve the docroot and the home page (a redirect to the installer or `update.php` doesn't count), bootstrap Drush and answer through the router, where the old one did, and then stay up without restarting.
4. **Commit or roll back.** If every check passes, the old container is removed. If anything fails after the stop, the Pod removes the new container, renames and starts the original one (no download, no rebuild), checks it is healthy again and puts `settings.php` back if it changed. A refresh in progress tells the runner's entrypoint to skip its startup repair pass, so the switch doesn't install modules or write config.

**Outcomes.** Core records each one on the environment (`runner_update_outcome`, `runner_update_message`, `runner_update_at`) and prints it:

| Outcome | Site | Runner | What to do |
| --- | --- | --- | --- |
| `updated` | Serving | New | Nothing. |
| `already_current` | Serving | New | Nothing. |
| `preflight_failed` | Serving, untouched | Old, still vulnerable | Read the reason: registry or digest problem, PHP older than `--minimum-php`, an unhealthy site, no recent backup, or an agent that needs updating. Fix it and re-run. |
| `rolled_back` | Serving on the old runner | Old, still vulnerable | The new runner broke this site. The output names the stage that failed. Read the Pod job log under Admin → Servers, fix it, and re-run. |
| `rollback_failed` | Possibly down; the environment is marked failed | Unknown | Manual recovery (below). |
| `recovery_pending` | Unknown | Unknown | Core lost track of the job or the Pod has an unfinished refresh. Core won't start another one for that environment until the Pod shows the refresh is settled. Check the Pod (below). |

**Finding environments still on a vulnerable runner.** Run the list command. It only calls an environment current when the Pod reports that the image it actually runs carries the pinned registry digest, never because the image name matches. Anything else is listed as `on an older runner image`, including environments that were rolled back. `runner_update_outcome` on the environment tells you why.

**Backups.** Production environments are only updated when they have a completed backup from the last `LIFNA_RUNNER_REFRESH_BACKUP_HOURS` hours (24; 0 turns the check off). A rollback puts the old container back but doesn't restore data: anything the new runner wrote to the database or files stays. Lifna never restores a database or volume automatically, because that would discard real users' changes. If a site's data needs restoring after a failed update, restore it from that backup by hand, knowingly.

**Timeouts.** Core gives a refresh job 32 minutes. The Pod spends up to 15 on pulling and checking the image and 5 on health checks, and keeps 10 back so a rollback always finishes inside the job's time. If Core still hears nothing, it reports `recovery_pending` rather than send the update again.

**Upgrade order.** Update the Pod agents first (lifna-pod with `environment.refresh-runner@1`), then deploy this Core change. Core refuses to update runners on a Pod that doesn't offer the operation, with an "agent update" message, and never falls back to the old destroy-and-recreate.

**Agent restarts.** The Pod keeps a journal of each refresh in `/etc/lifna-pod/runner-transactions/` (written before each step). When the agent starts, before it runs any job, it finishes a committed refresh (removing the old container) and rolls back anything earlier. While a refresh is unresolved, the Pod refuses to deploy, start, stop, back up, restore or remove that environment.

**Manual recovery** is needed after `rollback_failed`, or when `recovery_pending` doesn't clear after the agent restarts. On the Pod:

```bash
sudo cat /etc/lifna-pod/runner-transactions/lifna-SITE-ENV.json   # original.id, candidate.id, stage, error
docker ps -a --filter label=lifna.site=SITE                       # the original is lifna-SITE-ENV--prev-<id> if the switch got that far
```

Fix the cause (often disk space or Docker itself) and restart the agent (`sudo systemctl restart lifna-pod`) to retry the recovery. Or put the original back by hand: `docker rm -f <candidate id>`, `docker rename <original id> lifna-SITE-ENV`, `docker start <original id>`, then move the journal into `runner-transactions/history/`. The copy of `settings.php` from before the refresh is in `/var/www/html/.lifna-runner-<id>/` in the environment's volume. Then run the list command again.

## Tenant sites on the Hetzner host

Run **Weekly Drupal runner rebuild** from the Actions tab once the official images carry the fix. It builds from the commit production runs, verifies the images and lists containers still on the old image. Then on the host:

```bash
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan lifna:refresh-runner-containers --recreate --canary=SITE_SLUG/ENV_SLUG'
```

## Core

On Laravel Cloud, watch Laravel's status page and blog. If they announce a new base image rather than an in-place patch, redeploy the environment. Confirm with `php -v` from Laravel Cloud's command runner.

On the Hetzner host, once Ubuntu publishes the fixed packages:

```bash
sudo apt-get update && sudo apt-get install --only-upgrade 'php8.3*'
sudo systemctl restart php8.3-fpm
sudo supervisorctl restart 'lifna-queue:*'
dpkg-query -W 'php8.3-fpm'
```

If a fix is not available yet, read the advisory's mitigations. The critical issues often need a non-default setting, so check whether Lifna's images or tenant sites use it.
