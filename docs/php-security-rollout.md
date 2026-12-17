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

1. Wait until the official images carry the fix. Check the "Supported tags" list on Docker Hub's `php` page for the fixed versions, or run `docker run --rm public.ecr.aws/docker/library/php:8.4-apache php -v`. The runner builds from the ECR Public mirror, which follows Docker Hub shortly after.
2. Run **Publish Drupal runner images** from the Actions tab with `minimum_php` set to the fixed versions, for example `8.3.31 8.4.20 8.5.6`. The run fails instead of publishing if an upstream image is still on an old version; re-run it later.
3. Copy the three `LIFNA_RUNNER_IMAGE_8_X=…@sha256:…` lines from the run summary into Core's environment variables on Laravel Cloud and redeploy Core. Pods only pull a tag they don't already have, so without the digest a Pod keeps its old runner. Agents from v0.3.1 also pull tags before recreating, but the digest is what lets Core check which image each container runs.
4. Try one non-production environment first:

   ```bash
   php artisan lifna:recreate-env SITE_SLUG ENV_SLUG
   php artisan lifna:refresh-runner-containers --site=SITE_SLUG
   ```

   Open the site and check `drush php:eval 'echo PHP_VERSION;'` from the environment's shell.
5. Recreate the rest, one environment at a time:

   ```bash
   php artisan lifna:refresh-runner-containers            # lists what is still on an older image
   php artisan lifna:refresh-runner-containers --recreate # recreates those, one by one
   ```

   Each site is down while its container restarts, usually under a minute; data volumes are kept. A failure is printed and the command carries on with the next environment. Re-run the list afterwards; it should report no stale environments.

## Tenant sites on the Hetzner host

Run **Weekly Drupal runner rebuild** from the Actions tab once the official images carry the fix. It builds from the commit production runs, verifies the images and lists containers still on the old image. Then on the host:

```bash
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan lifna:refresh-runner-containers --recreate'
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
