# Release notes - 2026-06-11

## Application changes

- Security-update review environments now use a separate test-site domain from `LIFNA_TEST_SITE_DOMAIN`, defaulting to `lifna.site`.
- Update environment URLs are generated as `https://site-upd-YYYYMMDDHHMM.<site>.lifna.site` in production.
- Real tenant provisioning now chooses the tenant host domain by environment type, so update environments no longer consume the main `lifna.io` tenant namespace.
- Environment pages now use a sticky control navbar with grouped dropdowns for quick links, Drupal maintenance, data access, shell, backups, exports, and env vars.
- Release docs now mention the new test-site domain and DNS wildcard requirements.

## Server changes before deploy

- Add or confirm this production env var in `/home/lifna/app/.env`:

```dotenv
LIFNA_TEST_SITE_DOMAIN=lifna.site
```

- Add DNS records pointing to the Lifna server IP:

```text
*.lifna.site       A  <server-ip>
*.*.lifna.site     A  <server-ip>
```

- Keep the existing Lifna DNS records in place:

```text
app.lifna.io       A  <server-ip>
lifna.io           A  <server-ip>
*.lifna.io         A  <server-ip>
*.*.lifna.io       A  <server-ip>
```

## Deploy notes

- No new database migration is included in this release, but still run the normal deploy sequence with `php artisan migrate --force`.
- Rebuild Laravel caches after the new env var is present so `config('lifna.test_site_domain')` is cached correctly.
- Restart queues after deploy so security-update workers use the new config.

Manual server sequence, if not using GitHub Actions:

```bash
sudo -u lifna git -C /home/lifna/app pull
sudo -u lifna bash -lc 'cd /home/lifna/app && composer install --no-dev --optimize-autoloader'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan migrate --force'
sudo -u lifna bash -lc 'cd /home/lifna/app/docker/drupal-runner && ./build.sh'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan queue:restart'
supervisorctl restart lifna-queue:*
```

## Post-deploy checks

- Confirm config is visible on the server:

```bash
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan config:show lifna.test_site_domain'
```

- Create or run a security-update review environment and confirm the generated URL ends with `.lifna.site`, not `.lifna.io`.
- Open the review environment URL and confirm DNS, Traefik routing, and HTTPS certificate issuance work.
- Open a production environment page and check the sticky environment controls at desktop and mobile widths.
