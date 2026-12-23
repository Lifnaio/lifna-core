# Lifna — Simple Drupal Hosting Platform

A Laravel 11 SaaS MVP for hosting small Drupal CMS sites with automatic security updates, branch preview environments, and agency reseller billing.

**EU-hosted · GDPR-aware · Drupal-first**

To run Lifna on your own servers, see [docs/SELF-HOSTING.md](docs/SELF-HOSTING.md).

---

## Tech Stack

- **PHP 8.3+** / **Laravel 11**
- **MySQL / MariaDB** (SQLite supported for testing)
- **Redis** (optional — database driver by default)
- **Stripe / Laravel Cashier** for payments
- **Spatie Permission** for roles
- **Tailwind CSS 3** built by Vite (`npm run build`); the palette lives in `tailwind.config.js`
- **Pest PHP** for tests

---

## Local Setup

### With DDEV (recommended)

[DDEV](https://ddev.readthedocs.io/) is the recommended local dev environment. It handles PHP, MySQL, and Nginx with no manual configuration.

```bash
# 1. Start DDEV
ddev start

# 2. One-command setup (installs deps, migrates, seeds, builds assets)
ddev lifna-setup

# 3. Bring up the real provisioning stack (Drupal runner image + Traefik)
./scripts/lifna-stack-up.sh

# 4. Add wildcard hosts entry (one-time)
sudo bash -c 'echo "127.0.0.1 lifna.test" >> /etc/hosts'
```

For each Drupal site you create through the UI, also add an /etc/hosts entry for its hostname (e.g. `drupal.lifna.test`, `develop.drupal.lifna.test`), or set up dnsmasq to wildcard `*.lifna.test → 127.0.0.1`.

**URLs:**
- Lifna admin app: `https://lifna.ddev.site`
- Drupal sites: `http://<slug>.lifna.test:8080`
- Local email inbox: `https://lifna.ddev.site:8026` (DDEV Mailpit, MailHog-compatible SMTP on port `1025`)
- Traefik dashboard: `http://localhost:8081`

The runner images can also be rebuilt directly:

```bash
cd docker/drupal-runner
./build.sh
```

This builds `lifna/drupal-runner:8.3`, `lifna/drupal-runner:8.4`, `lifna/drupal-runner:8.5`, and the compatibility alias `lifna/drupal-runner:1.0` pointing at PHP 8.4. If provisioning fails with `pull access denied for lifna/drupal-runner`, the host cannot see the local runner images. Build them on the same Docker host that runs the queue worker, then restart the failed provisioning action from Lifna.

**Demo accounts (created by seeder):**

| Role | Email | Password |
|---|---|---|
| Admin | admin@lifna.io | password |
| Customer | demo@example.com | password |
| Agency | agency@example.com | password |

**Useful DDEV commands:**

```bash
ddev artisan migrate:fresh --seed   # reset DB
ddev artisan tinker                  # Laravel REPL
ddev artisan lifna:security-updates # trigger security check
ddev artisan lifna:backup-sites     # trigger backups
ddev artisan test                   # run test suite
ddev composer require <package>     # add a dependency
ddev npm run dev                    # Vite dev server
ddev logs                           # view logs
ddev ssh                            # shell into web container
```

The queue worker runs automatically as a background daemon inside the DDEV web container (configured in `.ddev/config.yaml`). It listens to:

```text
provisioning,deployments,security-updates,backups,usage,deletions,default
```

To tail its output:
```bash
ddev exec supervisorctl tail -f queue
```

## Public Documentation

Customer-facing setup documentation lives in the app at `/docs/setting-up-a-site`.

#### Adding Stripe test keys

Edit `.env` (DDEV auto-copies `.env.example` on first start if `.env` doesn't exist):

```bash
ddev exec bash -c 'echo "STRIPE_KEY=pk_test_..." >> .env'
ddev exec bash -c 'echo "STRIPE_SECRET=sk_test_..." >> .env'
```

---

### Without DDEV (manual)

#### Prerequisites

- PHP 8.3+
- Composer 2.x
- MySQL 8.0+ / MariaDB 10.6+ (or SQLite for quick start)
- Node.js 20+ / npm

#### Setup

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Edit `.env` with your DB credentials and Stripe test keys, then:

```bash
php artisan migrate
php artisan db:seed
php artisan serve
```

Visit: http://localhost:8000

#### Queue worker

```bash
php artisan queue:work --queue=provisioning,deployments,security-updates,backups,usage,deletions,default
```

#### Scheduler

```cron
* * * * * cd /path/to/Lifna && php artisan schedule:run >> /dev/null 2>&1
```

Or trigger commands manually:
```bash
php artisan lifna:backup-sites
php artisan lifna:security-updates
php artisan lifna:collect-usage
php artisan lifna:process-payouts
php artisan lifna:process-deletions
```

#### Tests

```bash
php artisan test
# or
./vendor/bin/pest
```

---

## Stripe Test Setup

1. Create a free Stripe account at https://stripe.com
2. Go to **Developers → API keys** and copy your **test mode** keys
3. Add them to `.env`:
   ```env
   STRIPE_KEY=pk_test_...
   STRIPE_SECRET=sk_test_...
   ```
4. Install the [Stripe CLI](https://docs.stripe.com/stripe-cli) (`brew install stripe/stripe-cli/stripe`) and forward webhooks to your DDEV-hosted Lifna app:
   ```bash
   ./scripts/stripe-listen.sh
   ```
   This runs `stripe listen --forward-to https://lifna.ddev.site/stripe/webhook` and prints a webhook signing secret.
5. Copy the printed `whsec_...` into `.env` as `STRIPE_WEBHOOK_SECRET=...` and restart the queue worker (`ddev restart`).

**Test card numbers:**
- Success: `4242 4242 4242 4242`
- Decline: `4000 0000 0000 0002`

---

## Architecture

### Service Layer

Business logic lives in `app/Services/`. Controllers are thin.

| Service | Responsibility |
|---|---|
| `SiteProvisioningService` | Provision/delete sites and environments (mock or real) |
| `EnvironmentService` | Create/delete environments, health checks |
| `DeploymentService` | Full deploy pipeline (composer, drush updb/cim/cr, health check) |
| `BackupService` | Manual, automated, pre-deploy, pre-sync backups |
| `SecurityUpdateService` | Automated security update detection, approval, deploy |
| `UsageService` | Collect and evaluate usage metrics against limits |
| `BillingService` | Stripe subscription management, billing state |
| `AgencyPayoutService` | Markup accrual, payout ledger management |
| `SyncService` | Environment-to-environment data sync (with GDPR warning) |
| `DataExportService` | DDEV-friendly DB/files export with expiring download links |
| `DeletionService` | GDPR-compliant deletion workflows for accounts/sites |

### Provisioning

`LIFNA_PROVISIONING_DRIVER=real` runs Docker-backed Drupal environments. Each Lifna environment becomes one container named `lifna-{site_slug}-{env_slug}` on the `lifna-net` Docker network, with code and SQLite DB stored in a named Docker volume.

For a new Drupal CMS site, the production provisioning flow is:

1. `ProvisionSiteJob` starts on the `provisioning` queue and marks the Action running.
2. `RealSiteProvisioningService` creates the Docker network/volume and starts the runner image for the site's PHP version.
3. The runner entrypoint scaffolds `drupal/cms`, installs Composer dependencies, ensures Drush exists, and writes SQLite/trusted-host settings.
4. Lifna writes platform-managed `lifna.settings.php` for Redis, MariaDB, and SMTP settings.
5. The initial deploy runs `composer install`. If Drupal is already installed it also runs `drush updb`, `drush cim` when config exists, `drush cr`, and a health check; otherwise it leaves the browser installer available at the site URL.
6. Failure at any step marks the Environment/Site/Action failed and records the useful Docker or Drush output.

Production URLs are based on `LIFNA_DOMAIN=lifna.io`:

```text
project.lifna.io
develop.project.lifna.io
{preview}.project.lifna.io
```

Disposable security-update review sites use `LIFNA_TEST_SITE_DOMAIN=lifna.site`:

```text
site-upd-202606111230.project.lifna.site
```

In production Traefik owns public `:80` and `:443`, terminates HTTPS with
Let's Encrypt, and routes tenant domains to Drupal containers on `lifna-net`.
Nginx serves the Laravel app and marketing site behind Traefik on host port
`8080`; it should not bind public `:80`/`:443`.

Local DDEV keeps `LIFNA_DOMAIN=lifna.test` and Traefik on port `8080`.

#### Artifact deploys (off by default)

An environment deploys either from Git (the default: `git reset` and `composer install` inside the container) or from a signed release. With `LIFNA_ARTIFACT_DEPLOYS=true`, an environment switched to `artifact` deploys like this:

1. Lifna looks up the branch's current commit with a read-only token in a throwaway container.
2. It reuses the published release for that commit and environment type, or builds one in an isolated build container (`lifna:build-release` runs the same build by hand).
3. It checks the release's signature and digest, streams it into the environment container and swaps the code. Uploaded files, `settings.local.php`, `lifna.settings.php`, `db/`, private files, `.env` and any existing `.git` checkout are kept; a `settings.php` is kept only when the release has none.
4. Composer and build commands are skipped, because the release already contains their output. The usual runtime config, `drush updb`, `cim`, `cr` and health check follow.

```bash
php artisan lifna:deploy-strategy {site} {environment}            # show
php artisan lifna:deploy-strategy {site} {environment} artifact   # or git
```

Turning `LIFNA_ARTIFACT_DEPLOYS` off sends every environment back to Git deploys on its next deploy, without changing their setting.

#### Drupal runner image

Build on the Docker host before creating sites:

```bash
cd /home/lifna/app/docker/drupal-runner
./build.sh
docker image inspect lifna/drupal-runner:8.3 lifna/drupal-runner:8.4 lifna/drupal-runner:8.5
```

Lifna offers PHP `8.4` (the default) and `8.5` during site creation and on the project Runtime card. PHP `8.3` is still built and runs existing sites, but new sites can't choose it (`lifna.legacy_php_versions`); it has upstream security support until the end of 2027. Runtime selection is site-wide: production, staging, and preview environments all use the site's configured PHP version. Changing it requires confirmation, then Lifna restarts each provisioned environment so containers pick up the new runner image. The runner images contain Apache, Composer, Git, Node/npm, SQLite, MariaDB client tooling, PHP `pdo_mysql`/`mysqli`/`bcmath`, and the Lifna bootstrap scripts:

For emergency PHP security updates, use the [PHP security rollout runbook](docs/php-security-rollout.md). Rebuilding the images does not update existing containers.

- `entrypoint.sh` scaffolds or clones a Drupal codebase and starts Apache.
- `lifna-heal.sh` repeatedly repairs known partial Drupal CMS install states during first boot.
- `lifna-sqlite3mysql` wraps SQLite to MariaDB conversion with Drupal's `NOCASE_UTF8` collation registered.

### Queue Names

Jobs are dispatched to named queues for priority management:
- `provisioning` — site creation
- `deployments` — deploy jobs
- `security-updates` — security update checks
- `backups` — backup jobs
- `usage` — usage collection
- `deletions` — GDPR deletion processing

Production should run Redis queues:

```bash
php artisan queue:work redis --queue=provisioning,deployments,security-updates,backups,usage,deletions,default --sleep=3 --tries=3 --timeout=1800 --max-time=3600
```

Tenant certificates are managed by Traefik. Lifna regenerates the dynamic route
file and warms HTTPS hosts with:

```bash
php artisan lifna:ensure-certificates
```

That first HTTPS request asks Traefik to issue the Let’s Encrypt certificate;
Traefik handles normal renewal from its ACME store afterwards. If a deleted site
still responds, clean stale Docker containers, volumes, and routes with:

```bash
php artisan lifna:cleanup-tenants
```

### Scheduler

Configured in `routes/console.php`:
- **Daily 02:00** — automated backups
- **Tuesday 03:00** — security update checks
- **Daily 00:30** — usage collection
- **1st of month 06:00** — agency payout calculation
- **Daily 04:00** — process scheduled deletions
- **Every 30 minutes** — verify custom domains and warm tenant certificates
- **Hourly** — clean stale tenant Docker resources and routes

---

## Key Features

### Site URL Structure

```
my-site.lifna.io          → production/live
develop.my-site.lifna.io  → develop/test
{branch}.my-site.lifna.io → preview environments
```

### Free Trial Logic

- Free for 60 days from site creation
- Billing activates when a custom domain is added
- Sites over 60 days without billing show "billing required" state
- Sites are **not** automatically deleted — user can request extension via support ticket

### Agency Billing

```
Client pays Lifna: £45/month
Lifna keeps base: £25/month
Agency markup accrued: £20/month
Monthly payout calculated to agency
```

Agencies with 10+ active paying sites can apply for a 10% volume discount.

### GDPR/UK GDPR

- Consent timestamps stored at registration (terms, privacy, DPA, marketing)
- Account deletion requests scheduled with retention period
- Site/environment data deletion via `DeletionService`
- Data exports for DDEV/local dev with expiry and GDPR warning
- No personal data or secrets in deploy logs
- Git tokens encrypted at rest
- Environment variables encrypted at rest
- Legal page placeholders (require solicitor review before production)

### Automatic Security Updates

1. Weekly scheduled check runs `SecurityUpdateCheckJob` per site
2. Creates a `lifna-security-updates/YYYY-MM-DD-HHMM` branch
3. Runs Composer security update (mock in MVP)
4. Deploys to a temporary update environment
5. Runs health checks
6. Creates `SecurityUpdateApproval` record — **manual approval required by default**
7. User approves → merges to main and deploys live
8. User rejects → update branch cancelled

---

## Roles

| Role | Access |
|---|---|
| `admin` | Full platform access, admin panel |
| `agency` | Agency dashboard, client site management |
| `customer` | Own sites, support tickets |

---

## Project Structure

```
app/
  Console/Commands/     # artisan commands (backup, security updates, usage, payouts, deletions)
  Http/Controllers/     # Thin controllers
    Admin/              # Admin-only controllers
    Agency/             # Agency-only controllers
    Auth/               # Login/register
  Jobs/                 # Queue jobs
  Models/               # Eloquent models
  Policies/             # Gate policies (Site, SupportTicket)
  Providers/            # AppServiceProvider (registers provisioning driver)
  Services/             # All business logic

database/
  migrations/           # All migrations in order
  seeders/              # DatabaseSeeder (admin + demo users)
  factories/            # Model factories for testing

resources/views/
  layouts/              # app.blade.php, guest.blade.php
  marketing/            # Landing page, privacy, terms, DPA, subprocessors
  auth/                 # login, register
  dashboard/            # Main dashboard
  sites/                # index, create, show, export
  environments/         # show
  deployments/          # index, show
  backups/              # index
  security-updates/     # index, show
  support/              # index, create, show
  agency/               # dashboard
  admin/                # dashboard, sites, users, agencies, support
  account/              # index (account settings + GDPR deletion)

routes/
  web.php               # All web routes
  console.php           # Scheduler entries

tests/
  Feature/              # All feature tests
```

---

## Laravel Cloud

The control plane can also run on Laravel Cloud with `LIFNA_LOCAL_DOCKER=false`. It can't host tenant containers there. See [docs/LARAVEL-CLOUD.md](docs/LARAVEL-CLOUD.md) for the environment, resources, workers and variables.

## Hetzner Deployment Notes

Production is bootstrapped by cloud-init on Ubuntu 24.04. The cloud-init template at `scripts/cloud-init/hetzner-lifna.yaml` clones this repo and runs `scripts/deploy-hetzner.sh`, so there is one canonical server bootstrap path. The bootstrap installs PHP 8.3, MariaDB, Redis, Docker, nginx, Supervisor, Traefik, the shell broker, and builds the PHP 8.3/8.4/8.5 Drupal runner images. Traefik serves public HTTPS for `app.lifna.io`, `lifna.io`, and tenant `*.lifna.io` routes; nginx listens privately behind Traefik on port `8080`.

Preferred first run on a fresh Hetzner server:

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

Bootstrap logs are written on the server to `/var/log/lifna-cloud-init-bootstrap.log`.

Manual bootstrap for an existing Ubuntu 24.04 server:

```bash
export LIFNA_REPO_URL=https://github.com/your-org/lifna.git
export DOMAIN=app.lifna.io
export ACME_EMAIL=ops@lifna.io
sudo -E bash scripts/deploy-hetzner.sh
```

Then configure the app:

```bash
sudo -u lifna cp /home/lifna/app/.env.production.example /home/lifna/app/.env
sudo -u lifna nano /home/lifna/app/.env
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan key:generate'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan migrate --force'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan db:seed --class=DatabaseSeeder --force'
sudo -u lifna bash -lc 'cd /home/lifna/app/docker/drupal-runner && ./build.sh'
supervisorctl reread && supervisorctl update
supervisorctl restart lifna-queue:*
```

Required production `.env` values:

```env
APP_URL=https://app.lifna.io
QUEUE_CONNECTION=redis
REDIS_QUEUE_RETRY_AFTER=1800
LIFNA_DOMAIN=lifna.io
LIFNA_PROVISIONING_DRIVER=real
LIFNA_DOCKER_NETWORK=lifna-net
LIFNA_RUNNER_IMAGE=lifna/drupal-runner:1.0
LIFNA_DEFAULT_PHP_VERSION=8.4
LIFNA_RUNNER_IMAGE_8_3=lifna/drupal-runner:8.3
LIFNA_RUNNER_IMAGE_8_4=lifna/drupal-runner:8.4
LIFNA_RUNNER_IMAGE_8_5=lifna/drupal-runner:8.5
LIFNA_DOCKER_BIN=docker
MAIL_MAILER=smtp
MAIL_SCHEME=null
MAIL_HOST=smtp.resend.com
MAIL_PORT=587
MAIL_USERNAME=resend
MAIL_PASSWORD=...
MAIL_ENCRYPTION=tls
MAIL_MARKDOWN_THEME=lifna
LIFNA_SMTP_HOST=smtp.resend.com
LIFNA_SMTP_PORT=587
LIFNA_SMTP_USERNAME=resend
LIFNA_SMTP_PASSWORD=...
LIFNA_SMTP_ENCRYPTION=tls
```

DNS:

```text
app.lifna.io       A → server IP
lifna.io           A → marketing host/server IP
*.lifna.io         A → server IP
*.*.lifna.io       A → server IP
*.lifna.site       A → server IP
*.*.lifna.site     A → server IP
```

When updating production code:

```bash
sudo -u lifna git -C /home/lifna/app pull
sudo -u lifna bash -lc 'cd /home/lifna/app && composer install --no-dev --optimize-autoloader'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan migrate --force'
sudo -u lifna bash -lc 'cd /home/lifna/app/docker/drupal-runner && ./build.sh'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache'
sudo -u lifna bash -lc 'cd /home/lifna/app && php artisan queue:restart'
supervisorctl restart lifna-queue:*
```

## Git workflow and production deploy

Feature branches are created from `develop` and merge back into `develop` by
pull request. CI runs for every pull request into `develop`. When a release is
ready, open a release pull request from `develop` into `main`; CI runs again on
that pull request and on the merge. **Merging into `main` never deploys.**
Production deploys only when a GitHub Release is published.

CI runs through `.github/workflows/deploy-production.yml`.
The workflow installs PHP dependencies, builds frontend assets, runs Pint,
Rector, Larastan/PHPStan, ESLint, Blade formatting checks, and the Pest suite
with a 20% minimum coverage threshold. It uploads the coverage artifact and
builds the Drupal runner image.

### Releasing to production

1. Merge the release pull request into `main` and wait for CI to pass.
2. In GitHub, **Releases → Draft a new release**, create a tag such as
   `v1.4.0` on `main`, write or generate the release notes, and publish it.
   Pre-releases never deploy.
3. Publishing runs the same checks on the tagged commit, then deploys it. The
   deploy job SSHes into the Hetzner server, resets `/home/lifna/app` to the
   tagged commit, installs Composer dependencies, appends any new keys from
   `.env.production.example` into `.env` without overwriting existing values,
   records the tag in `LIFNA_APP_VERSION` (shown in the sidebar, linked to the
   release notes), writes the production edge routes, creates a timestamped
   MySQL backup under `/home/lifna/deploy-backups`, runs migrations, rebuilds
   the Drupal runner image, refreshes Laravel caches, restarts the queue
   workers, and smoke-checks `https://app.lifna.io/login` and `https://lifna.io`.

Only one production deploy runs at a time; a second release waits for the first.

### Hotfixes

Create a `hotfix/…` branch from the live release tag, open a pull request, and
once CI passes publish a release (for example `v1.4.1`) targeting that branch.
That deploys the hotfix without shipping anything else merged to `main`. Then
merge the hotfix back into `main` and `develop`.

### Rollback

If any remote deploy step fails after the previous app SHA has been captured,
the workflow automatically resets `/home/lifna/app` back to that SHA, restores
the previous version label, refreshes Composer/autoload/cache state, restarts
queues, and reruns the smoke checks. The database backup path is printed in the
failed workflow log. Database restores are manual by design, because a failed
deploy may have run migrations that need operator review before data is
restored.

To roll back manually, run **CI and deploy production** from the Actions tab
with **Use workflow from** set to the earlier release tag (for example
`v1.3.2`). That redeploys that release. To go to a commit that has no release,
pick any release tag and set `rollback_sha` to the known good commit. A manual
run started from a branch instead of a tag runs CI but never deploys.

Enable branch protection for both `develop` and `main` in GitHub:

- Require a pull request before merging
- Require status checks to pass
- Select `Test application` and `Build Drupal runner`
- Require branches to be up to date before merging

Use `develop` as the integration branch: feature PRs target `develop`; release
PRs target `main`. Do not merge feature branches directly into `main`.

Required repository or environment secrets:

```text
PRODUCTION_SSH_HOST            # server hostname or IP
PRODUCTION_SSH_PRIVATE_KEY     # private key allowed to SSH to the server
```

Optional secrets:

```text
PRODUCTION_SSH_USER            # defaults to lifna
PRODUCTION_SSH_PORT            # defaults to 22
PRODUCTION_APP_DIR             # defaults to /home/lifna/app
```

The SSH user needs passwordless sudo for Supervisor queue restarts. For the
default `lifna` user, add this sudoers rule on the server:

```bash
sudo visudo -f /etc/sudoers.d/lifna-deploy
```

```text
lifna ALL=(root) NOPASSWD: /usr/bin/supervisorctl
```

Deploy env syncing is additive only. When new production environment variables
are added to `.env.production.example`, `scripts/sync-env-defaults.sh` appends
missing keys to the server `.env`; it never changes existing production values
or secrets.

---

## Legal

This MVP includes placeholder legal pages for:
- Privacy Policy
- Terms of Service
- Data Processing Agreement (DPA)
- Subprocessors list

**These placeholders require review and completion by a qualified solicitor and data protection specialist before any production use.** Do not use as-is for a live service.

---

## Development workflow

```bash
# Run the full test suite (in-memory SQLite, mock provisioner — no Docker needed)
ddev composer test
# or
ddev artisan test

# Check coding standards (Laravel Pint)
ddev composer lint

# Auto-format the codebase
ddev composer format

# Lint + tests in one shot
ddev composer check
```

`tests/TestCase.php` rebinds `SiteProvisioningService` to the in-memory mock for every
test, so the suite never touches Docker / external services.

---

## Contributing

This is an MVP codebase. Key areas for extension:

- [ ] Real `RealSiteProvisioningService` using Docker + Nginx
- [ ] Stripe webhook handling for subscription lifecycle
- [ ] Email notifications for deploy success/failure, update approvals
- [ ] Real Drupal security advisory API integration
- [ ] Full DNS automation for custom domains
- [ ] Two-factor authentication
- [ ] API for CI/CD integration
- [ ] Terraform/Ansible for Hetzner provisioning

---

*Lifna — Simple Drupal hosting that keeps itself up to date.*

## Licence

Apache License 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE). The licence doesn't grant use of the Lifna name or logo.
