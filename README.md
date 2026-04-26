# Lifna — Simple Drupal Hosting Platform

A Laravel 11 SaaS MVP for hosting small Drupal CMS sites with automatic security updates, branch preview environments, and agency reseller billing.

**EU-hosted · GDPR-aware · Drupal-first**

---

## Tech Stack

- **PHP 8.3+** / **Laravel 11**
- **MySQL / MariaDB** (SQLite supported for testing)
- **Redis** (optional — database driver by default)
- **Stripe / Laravel Cashier** for payments
- **Spatie Permission** for roles
- **Tailwind CSS** (CDN in development, build process available)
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
- Traefik dashboard: `http://localhost:8081`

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

The queue worker runs automatically as a background daemon inside the DDEV web container (configured in `.ddev/config.yaml`).

To tail its output:
```bash
ddev exec supervisorctl tail -f queue
```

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

`LIFNA_PROVISIONING_DRIVER=mock` (default) — all provisioning is simulated via `MockSiteProvisioningService`. Replace with `real` and implement `RealSiteProvisioningService` for Hetzner deployment.

### Queue Names

Jobs are dispatched to named queues for priority management:
- `provisioning` — site creation
- `deployments` — deploy jobs
- `security-updates` — security update checks
- `backups` — backup jobs
- `usage` — usage collection
- `deletions` — GDPR deletion processing

### Scheduler

Configured in `routes/console.php`:
- **Daily 02:00** — automated backups
- **Tuesday 03:00** — security update checks
- **Daily 00:30** — usage collection
- **1st of month 06:00** — agency payout calculation
- **Daily 04:00** — process scheduled deletions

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

## Hetzner Deployment Notes

When deploying to Hetzner EU:

1. Set `LIFNA_PROVISIONING_DRIVER=real` and implement `RealSiteProvisioningService`
2. Use a Hetzner Object Storage bucket for backups (swap `BackupService` storage disk to `s3`)
3. Configure proper DNS wildcards for `*.lifna.io` and `*.*.lifna.io`
4. Use Let's Encrypt / Certbot for SSL
5. Set up Nginx with `proxy_pass` to Docker containers per environment
6. Consider Hetzner Volumes for persistent site data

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
