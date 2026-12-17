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
2. Core pins each runner tag to the digest it points at on ghcr.io (cached for 10 minutes) when it sends an environment to a Pod, so the new build is picked up without changing any setting. Pods only pull a tag they don't already have, which is why the digest matters. `LIFNA_RUNNER_IMAGE_8_X` set to an `…@sha256:…` reference overrides this and holds that version until you remove it.
3. Roll out, starting with a non-production canary:

   ```bash
   php artisan lifna:refresh-runner-containers            # lists what is still on an older image
   php artisan lifna:refresh-runner-containers --recreate --canary=SITE_SLUG/ENV_SLUG --stop-on-failure
   ```

   The canary is recreated and health-checked first; if it doesn't come back healthy, nothing else is touched. The rest follow one at a time, each health-checked, and `--stop-on-failure` stops at the first one that fails. Each site is down while its container restarts, usually under a minute; data volumes are kept. Re-run the list afterwards; it should report no stale environments.

   Environments that aren't production are always recreated before production ones, so with `--stop-on-failure` a runner that breaks sites stops on a test environment first. Previews that a Pilot security run is still building or testing are skipped, so the run isn't failed by a restart; its next preview starts on the new runner.

   **Nightly:** the same rollout runs every night at `LIFNA_RUNNER_ROLLOUT_AT` (03:30 by default) and does nothing when every environment is already current. Set `LIFNA_RUNNER_AUTO_ROLLOUT=false` to turn it off. `LIFNA_RUNNER_ROLLOUT_CANARY=SITE_SLUG/ENV_SLUG` is optional and puts that environment first. If anything fails, admins get an email and the rest wait for the next run.

   **Critical fix:** press **Roll out now** under Admin → Servers once the new images are published. It forgets the cached digests, so the build that just landed is used, and starts the same rollout within a minute instead of waiting for the night. The card there shows the last rollout's result.

## Tenant sites on the Hetzner host

Run **Weekly Drupal runner rebuild** from the Actions tab once the official images carry the fix. It builds from the commit production runs, verifies the images and lists containers still on the old image. Then on the host:

```bash
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan lifna:refresh-runner-containers --recreate --canary=SITE_SLUG/ENV_SLUG --stop-on-failure'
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
