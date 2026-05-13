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

For new servers, use cloud-init so the base host is reproducible:

```bash
cp scripts/cloud-init/hetzner-lifna.yaml /tmp/lifna-cloud-init.yaml
nano /tmp/lifna-cloud-init.yaml

hcloud server create \
  --name lifna-prod \
  --type cx32 \
  --image ubuntu-24.04 \
  --location nbg1 \
  --ssh-key "YOUR SSH KEY NAME" \
  --user-data-from-file /tmp/lifna-cloud-init.yaml
```

Cloud-init writes progress to:

```bash
/var/log/lifna-cloud-init-bootstrap.log
```

The cloud-init file calls `scripts/deploy-hetzner.sh`, so there is still one canonical bootstrap implementation.
It also enables fail2ban for SSH and configures UFW to allow only SSH, HTTP, and HTTPS inbound.

If you intentionally move SSH off port 22, set `SSH_PORT` in `/etc/lifna/bootstrap.env`
before first boot or before re-running `scripts/deploy-hetzner.sh`, and update the
GitHub Actions `PRODUCTION_SSH_PORT` secret to match.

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

Cloud-init is preferred for fresh servers. If you are bootstrapping an already-created Ubuntu 24.04 server, SSH in as `root` and run the same bootstrap manually:

```bash
git clone https://github.com/c-archer/Lifna.git /tmp/lifna
LIFNA_REPO_URL=https://github.com/c-archer/Lifna.git \
DOMAIN=app.lifna.io \
MARKETING_DOMAIN=lifna.io \
ACME_EMAIL=ops@lifna.io \
  bash /tmp/lifna/scripts/deploy-hetzner.sh
```

This installs nginx, PHP 8.3, MariaDB, Redis, Docker, Traefik, supervisor, clones the app, configures the queue worker, schedules the Laravel cron, creates the deploy sudoers rule, builds the Drupal runner image, and starts Traefik.
It also enables fail2ban and UFW with inbound access limited to SSH, HTTP, and HTTPS.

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

Normal app updates are deployed by GitHub Actions on push to `main`. Do not use cloud-init or `scripts/deploy-hetzner.sh` for day-to-day deploys.

Use `scripts/deploy-hetzner.sh` only when:

- creating a new server without cloud-init
- repairing/re-applying base server services
- rebuilding a production host from scratch
