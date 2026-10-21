# Emergency PHP security rollout

Use this runbook for CVE-2026-109618 and CVE-2026-109619. PHP identifies 8.3.36 and 8.4.27 as the first fixed upstream versions and recommends immediate updates. Distribution packages can contain backported fixes: verify the installed package revision against the vendor's advisory, not just `php -v`. See the [PHP advisory](https://www.php.net/archive/2026.php#2026-10-21-1).

Perform these steps on each production host. Record the inventory, package revisions, image IDs, and results. Arrange a change window, verify recent backups and recovery access, and expect an interruption for each tenant container. Do not rerun the full bootstrap script as a patch procedure.

## Inventory and control plane

1. List the running tenant containers and their image IDs, and compare with the Lifna environment inventory, including stopped environments and containers on other hosts:

   ```bash
   docker ps -a --filter 'label=lifna.environment_id' --format 'table {{.Names}}\t{{.Image}}\t{{.Status}}'
   docker images --no-trunc lifna/drupal-runner
   php -v
   dpkg-query -W 'php8.3*'
   ```

2. Check the OS vendor's security notice and package availability for both CVEs. Install the fixed PHP 8.3 packages for the host, including FPM, CLI and installed extensions. Restart `php8.3-fpm` and `lifna-queue:*` workers after updating; verify installed revisions and check the Laravel login and queue health. If fixed packages are unavailable, escalate and consider isolating public access until patched.

## Runner images and tenants

1. Confirm the upstream `php:8.3-apache` and `php:8.4-apache` images contain the fixes before proceeding. On the Docker host, build the runners; the build pulls the latest base tags:

   ```bash
   cd /home/lifna/app/docker/drupal-runner
   ./build.sh
   docker run --rm --entrypoint php lifna/drupal-runner:8.3 -v
   docker run --rm --entrypoint php lifna/drupal-runner:8.4 -v
   docker image inspect lifna/drupal-runner:8.3 lifna/drupal-runner:8.4 --format '{{.Id}} {{.RepoTags}}'
   ```

   Confirm PHP is at least 8.3.36 or 8.4.27 respectively. Do not roll out an image that fails verification. If the base tags are not yet updated, wait for the publisher or use a verified fixed image through a separately reviewed build.

2. Start with a representative non-production environment. For each provisioned environment, use its exact site and environment slugs:

   ```bash
   sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan lifna:recreate-env SITE_SLUG ENV_SLUG'
   ```

   The command replaces the container and preserves its data volume. It may change environment status and regenerates routes. Do not blindly recreate stopped, failed, installing, or temporary environments; investigate their state and coordinate with active work first. Stop the rollout on a failure and investigate before continuing.

3. After each recreation, compare the running container's `.Image` with the appropriate newly built image ID, check its health and PHP version, and smoke-test the public site and an upload. For example:

   ```bash
   docker inspect --format '{{.Image}} {{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{end}}' CONTAINER_NAME
   docker exec CONTAINER_NAME php -v
   ```

   The CLI version is a useful image check; also confirm the actual Apache container uses that image. Repeat for all applicable environments, then reconcile the inventory so no old image remains in service. Check stopped environments before they are brought back online.

If immediate patching is impossible, consult the PHP advisory for partial mitigations. They reduce specific attack paths but do not make an unpatched installation safe. Preserve evidence and follow incident response procedures if compromise is suspected.
