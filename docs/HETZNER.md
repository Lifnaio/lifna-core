# Hetzner deployment guide

A Lifna server has three roles in one host:

1. **Lifna app** — Laravel running under nginx + php-fpm, served at `app.lifna.io`
2. **Drupal runner containers** — one per site environment, managed by Lifna via Docker
3. **Traefik router** — routes `*.lifna.io` traffic to the right Drupal container, terminates HTTPS via Let's Encrypt

## 1. Provision the Hetzner Cloud server

- **Type**: CX22 (2 vCPU / 4 GB RAM) for the first dozen sites; scale to CX32 / CX42 as load grows
- **Image**: Ubuntu 24.04 LTS
- **Location**: `nbg1` / `fsn1` (Germany — keeps you in the EU for GDPR)
- **Volume**: Attach a Hetzner Volume (≥100 GB) and mount at `/var/lifna` — that's where SQLite DBs, files, backups, and per-site code live
- **Firewall**: Allow 22 (SSH), 80, 443 inbound. Block everything else.

## 2. DNS

In your DNS provider:

```
app.lifna.io     A  <server-ip>
*.lifna.io       A  <server-ip>     # wildcard for site URLs
*.*.lifna.io     A  <server-ip>     # wildcard for develop / preview env URLs
```

The wildcard records are what let `drupal.lifna.io`, `develop.drupal.lifna.io`,
and `feature-x.drupal.lifna.io` all resolve.

## 3. One-shot bootstrap

SSH in as `root` and run:

```bash
git clone https://github.com/YOUR_GITHUB/lifna.git /tmp/lifna
DOMAIN=app.lifna.io ACME_EMAIL=ops@lifna.io bash /tmp/lifna/scripts/deploy-hetzner.sh
```

This installs nginx, PHP 8.3, MariaDB, Redis, Docker, Traefik, supervisor, certbot,
clones the app, configures the queue worker, schedules the Laravel cron, and starts Traefik.

## 4. Configure `.env`

```bash
sudo -u lifna -i
cd app
cp .env.production.example .env
nano .env          # set DB_PASSWORD, STRIPE_SECRET, POSTMARK_TOKEN, AWS_*
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=DatabaseSeeder   # creates roles + admin user
```

## 5. Restart workers

```bash
supervisorctl restart lifna-queue:*
```

## 6. Stripe webhook

In the Stripe dashboard, create a webhook pointing at `https://app.lifna.io/stripe/webhook`
listening for at least:

- `customer.subscription.*`
- `invoice.payment_succeeded`
- `invoice.payment_failed`
- `customer.deleted`

Paste the signing secret into `.env` as `STRIPE_WEBHOOK_SECRET`.

## 7. Backups

Backups land in `/var/lifna/backups/{site}/{env}/db_*.sql.gz` plus `files_*.tar.gz`.

For off-host durability, mount Hetzner Object Storage as the Laravel `s3` filesystem disk
(see `.env.production.example`) and add a nightly `aws s3 sync` cron, or have the
backup-store step use the disk directly.

## 8. Monitoring

- App logs: `/home/lifna/app/storage/logs/`
- Queue logs: `/home/lifna/app/storage/logs/queue.log`
- Traefik logs: `docker logs lifna-traefik`
- Per-site Drupal logs: `docker logs lifna-{slug}-{env}`

Recommended: pipe `storage/logs/laravel.log` into Sentry by uncommenting `sentry/sentry-laravel`
in composer + `SENTRY_LARAVEL_DSN`.

## 9. Updates

```bash
sudo -u lifna -i
cd app
git pull
composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan config:clear
php artisan queue:restart   # graceful restart of all workers
```
