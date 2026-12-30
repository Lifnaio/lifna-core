# Running Lifna yourself

Lifna Core (this repository) and [Lifna Pod](https://github.com/lifnaio/lifna-pod) can be downloaded and run on your own infrastructure. Lifna Cloud is the managed service built from the same code.

Lifna Core is licensed under the Apache License 2.0 (see `LICENSE` and `NOTICE`). Lifna Pod and lifna-ui are MIT. The licence doesn't cover the Lifna name or logo, so if you run your own copy as a service, give it your own name.

This guide marks each part as **Available** (in the code and used today) or **Planned** (not built yet, or built but not documented or tested for self-hosting). Don't rely on a Planned item.

## What you are running

| Piece | What it does |
| --- | --- |
| Core | The Laravel app: dashboard, API, MCP server, queue workers and scheduler. It decides what should run and records everything. |
| Drupal containers | One Docker container per environment, from the `ghcr.io/lifnaio/drupal-runner` images (or ones you build from `docker/drupal-runner`). |
| Where containers run | Either the same server as Core (local Docker), or one or more Pods: Ubuntu servers running the Lifna Pod agent, which take signed jobs from Core. |

You choose where containers run with two settings:

| Setup | `LIFNA_LOCAL_DOCKER` | `LIFNA_POD_ENABLED` | `LIFNA_PROVISIONING_DRIVER` |
| --- | --- | --- | --- |
| Local development (DDEV) | `true` | `false` | `real` |
| One server: Core and sites together | `true` | `false` | `real` |
| Core on its own, sites on Pods | `false` | `true` | `real` |
| Both (a migration in progress) | `true` | `true` | `real` |

With Pods on, every new site runs on a server its owner has added. Only the one-server setups create sites without one.

`mock` pretends to create containers and is for tests and demos only. Never use it where customers have real sites.

## Requirements

- PHP 8.3 or 8.4, Composer 2, Node 20 or newer.
- MySQL 8 or MariaDB 10.6+. SQLite works for tests and quick local trials only.
- A queue worker and the scheduler (`php artisan schedule:run` every minute). Without them nothing is provisioned, deployed, backed up or updated.
- For local Docker: Docker on the Core server and the `lifna-net` network. The Hetzner bootstrap script sets these up.
- For Pods: Ubuntu 22.04 or 24.04 servers with root access, reachable from the internet on ports 80 and 443, that can reach Core over HTTPS.
- A domain with wildcard DNS for site URLs (`LIFNA_DOMAIN`, and `LIFNA_POD_DOMAIN` for sites on Pods).

## Local development

**Available.** DDEV runs Core and the Drupal containers on your machine with local Docker. See "Local Setup" in the README:

```bash
ddev start
ddev lifna-setup              # dependencies, migrations, demo data, assets
./scripts/lifna-stack-up.sh   # runner image and Traefik
```

The seeder creates demo accounts (`demo@example.com` and `agency@example.com`, password `password`) and an admin. It only does this outside production.

Running a Pod against a local Core is **Planned** as a documented setup. The agent needs to reach Core over HTTPS from a separate Ubuntu machine or VM, and Core refuses plain-HTTP enrolment URLs other than localhost.

## Production on one server

**Available.** `scripts/deploy-hetzner.sh` bootstraps an Ubuntu server with nginx, php-fpm, MySQL, supervisor (queue workers), Traefik and the shell broker. Despite the name, it only needs a fresh Ubuntu server. It has been used on Hetzner and hasn't been tested with other providers. Follow `docs/HETZNER.md` from step 1. In short:

1. Run the script as root.
2. Copy `.env.production.example` to `.env` and fill it in (below).
3. Run `php artisan key:generate`, then `php artisan migrate --force`.
4. Run `ADMIN_EMAIL=you@example.org ADMIN_PASSWORD='a long password' php artisan db:seed --class=DatabaseSeeder`. In production this creates only the roles and that admin, never the demo accounts. Alternatively, sign up through the app and run `php artisan lifna:super-admin you@example.org`.
5. Point DNS at the server: the app domain and the site wildcards.

## Core on its own, sites on Pods

**Available.** This is how Lifna Cloud runs: Core on Laravel Cloud, sites on Pods. `docs/LARAVEL-CLOUD.md` describes that setup. Any host that runs a Laravel app with a queue worker and scheduler works the same way.

1. Set `LIFNA_LOCAL_DOCKER=false` and `LIFNA_POD_ENABLED=true`.
2. Generate the key that signs jobs, with `php artisan lifna:pod-job-key`, and store it as `LIFNA_POD_JOB_SIGNING_KEY`.
3. Set `LIFNA_POD_CORE_URL` to Core's public HTTPS URL, and `LIFNA_POD_ACME_EMAIL` so Pods get certificates for the sites they serve.
4. Register a Pod with `php artisan lifna:pod-register "Pod 1" --pool=shared`. Core prints a one-time token that is valid for 15 minutes.
5. On the Pod server, download `deploy/install.sh` from lifna-pod, read it, and run `sudo bash install.sh --core-url https://your-core --token lpe_...`. See the lifna-pod README for what it installs.
6. `php artisan lifna:pod-list` lists Pods and their last heartbeat.
7. To have Lifna back up its own database, install `mariadb-dump` on Core and set the backup variables below. Without the tool Lifna skips that backup in this setup, so use your database host's backups.

Core can also create Pods for you at Hetzner, DigitalOcean or OVHcloud (`lifna:pod-create`, or from the admin area) when `LIFNA_HETZNER_API_TOKEN`, `LIFNA_DIGITALOCEAN_API_TOKEN` or the OVHcloud settings below are set. Servers are created in the location you choose. The defaults are `fsn1` for Hetzner, `lon1` for DigitalOcean and `UK1` for OVHcloud. Other providers are **Planned**: register those servers by hand instead.

For OVHcloud, create a Public Cloud project, then a service account under Identity and Access Management, and a policy that lets that account manage the project. Set `LIFNA_OVHCLOUD_CLIENT_ID`, `LIFNA_OVHCLOUD_CLIENT_SECRET` and `LIFNA_OVHCLOUD_PROJECT_ID`, and `LIFNA_OVHCLOUD_SUBSIDIARY` to the country your account is in. OVHcloud charges for disks, IPv4 addresses and backups separately, so check `LIFNA_OVHCLOUD_DISK_GB_MONTHLY`, `LIFNA_OVHCLOUD_IPV4_MONTHLY` and `LIFNA_OVHCLOUD_BACKUP_GB_MONTHLY` against its price list. Backup costs shown are the most they can be.

On a Pod-only install, the scheduler runs the site tasks (security audits, Drupal cron, preview cleanup) and skips the tasks that need Docker on Core itself. `docs/LARAVEL-CLOUD.md` lists them.

## Configuration

Every setting is in `config/lifna.php`, with an example in `.env.example` and `.env.production.example`. These are the ones a new install needs:

| Setting | Why |
| --- | --- |
| `APP_URL`, `APP_KEY`, `DB_*` | Laravel basics. Keep `APP_KEY` safe: secrets in the database are encrypted with it. |
| `LIFNA_DOMAIN`, `LIFNA_POD_DOMAIN` | Where site and environment URLs live. |
| `LIFNA_CANONICAL_URL` | The public address search engines should index. Every other host gets `noindex`. Set it to your own domain. |
| `MAIL_*` | Sign-up, verification and alert emails. Any SMTP server works. |
| `LIFNA_SMTP_*` | Optional relay for email sent by tenant Drupal sites. |
| `LIFNA_TWO_FACTOR_REQUIRED` | On by default. Everyone must set up an authenticator app. |
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | Only used by the seeder. |

Integrations are optional. Each one stays hidden or inactive until you configure it:

| Integration | Settings | Without it |
| --- | --- | --- |
| GitHub (repository connect, deploy on push, preview environments) | `LIFNA_GITHUB_CLIENT_*`, `LIFNA_GITHUB_APP_*`, `LIFNA_GITHUB_WEBHOOK_SECRET` | Sites use the starter projects only. GitHub is the only Git host. Others are **Planned**. |
| Stripe billing | `STRIPE_*`, `LIFNA_*_STRIPE_PRICE_ID` | Plans can't be paid for. An admin can mark a site billing-exempt (Admin › Sites). A switch that turns billing off for the whole install is **Planned**. |
| Backups to S3-compatible storage | `LIFNA_BACKUPS_ENABLED`, `LIFNA_BACKUP_ENCRYPTION_KEY`, `AWS_*`, `LIFNA_BACKUP_OFFSITE_DISK` | No scheduled backups. Read `docs/production-backup-recovery-plan.md` before turning them on. |
| Error tracking and performance | `LIFNA_ERROR_TRACKING_ENABLED`, `LIFNA_PERFORMANCE_ENABLED` | Those tabs are hidden. |
| Bunny CDN | `LIFNA_BUNNY_ENABLED`, `LIFNA_BUNNY_API_KEY` | No CDN option. |
| Resend (sender domains for tenant sites) | `RESEND_API_KEY` | Tenant sites use the SMTP relay settings only. |
| AI task drafting | `LIFNA_OPENAI_API_KEY`, `LIFNA_SITE_TASKS_ENABLED` | Off. |

When you add a setting to the code, follow the four-corners rule in `CLAUDE.md`: `config/lifna.php`, both env examples and `.ddev/config.yaml`.

## Upgrades

**Available.** Pull a newer release, then run `composer install --no-dev`, `npm ci && npm run build`, `php artisan migrate --force` and restart the queue workers. Pods upgrade their own agent to `LIFNA_POD_AGENT_VERSION` unless you set `LIFNA_POD_AUTO_UPGRADE=false`. Upgrade Pods before deploying a Core release that needs a newer agent: its release notes say so. A Core release keeps working with older agents, but refuses the operations they don't support.

Tagged Core releases for self-hosters, with upgrade notes, are **Planned**. Today `main` is what Lifna Cloud runs.

## What's available and what's planned

| Feature | Status |
| --- | --- |
| Drupal sites from starters or a GitHub repository, production plus test and preview environments | Available |
| Deploys, rollbacks, deploy log, manual deploy gate for production | Available |
| Environment variables with inheritance, browser shell, Drush, Drupal logs | Available |
| Nightly security audit and automatic Drupal security updates (Pilot runs in Core) | Available. Needs a queue worker and scheduler. |
| Uptime checks, error tracking, performance | Available |
| Encrypted backups, offsite copies, restore | Available, off by default |
| Dedicated servers, resize, auto resize | Available at Hetzner, DigitalOcean and OVHcloud. At OVHcloud a resize only goes up, and planned bigger sizes are not offered where they grow the disk. |
| Agencies, teams, client billing | Available. Billing needs Stripe. |
| MCP server and CLI | Available |
| Database and files import from the browser | Planned. Today it is `ddev push lifna` from a terminal. |
| Git hosts other than GitHub | Planned |
| Applications other than Drupal | Not planned |
| Installing Core with one command | Planned |
| A documented local Pod setup | Planned |
| Turning billing off for a whole install | Planned |
| Tagged self-hosting releases | Planned |

## Getting help

Open an issue on [lifnaio/lifna-core](https://github.com/lifnaio/lifna-core/issues) for Core, or on lifna-pod for the agent. Self-hosted installs don't come with support. Lifna Cloud does.
