# Testing a pull request on a preview install

How to stand up a throwaway copy of Lifna core for a pull request, use it properly, and keep it away from production. Read [LARAVEL-CLOUD.md](LARAVEL-CLOUD.md) first: build command, compute and the full variable list are the same and are not repeated here.

## Keep it apart from production

A preview that shares anything below with production can change real customer sites. Check each one before the first sign-in.

| What | Preview must use | Why |
| --- | --- | --- |
| Database | Its own empty database | Core acts on every site and server it finds in its database. |
| `APP_KEY` | Its own (let Laravel Cloud generate it) | Production's key would decrypt production secrets if data were ever copied. |
| `LIFNA_POD_JOB_SIGNING_KEY` | Its own, from `php artisan lifna:pod-job-key` | Production Pods only accept jobs signed with production's key. A different key means the preview cannot instruct them even by mistake. |
| `LIFNA_BACKUP_ENCRYPTION_KEY`, `LIFNA_RELEASE_SIGNING_KEY` | Its own | Same reason. |
| Object storage bucket | Its own | Backups and exports are written and pruned there. |
| `STRIPE_KEY`, `STRIPE_SECRET`, price ids | Stripe **test mode** values | No real payments. Use Stripe's test cards. |
| `LIFNA_DOMAIN`, `LIFNA_POD_DOMAIN` | A test domain, never `lifna.io` or `lifna.site` | Site addresses and DNS records are built from these. |
| `LIFNA_BUNNY_API_KEY`, `LIFNA_POD_DNS` | Unset and `none`, unless the test domain has its own Bunny zone | With production's key the preview could add or remove production DNS records. |
| `LIFNA_HETZNER_API_TOKEN`, `LIFNA_DIGITALOCEAN_API_TOKEN` | Unset, or a token for a separate test project | With production's token "Add a server" orders real machines in the production project. |
| GitHub App and webhooks, Stripe webhooks | Leave pointing at production | The preview does not need them to create sites from a starter. Repository sites need a test GitHub App. |
| Mail | `MAIL_MAILER=log`, or a Resend test key | Sign-up links then appear in the log instead of reaching real inboxes. |

Do not import a production database dump into a preview.

## Deploy

1. Create the environment from the pull request branch with the build and deploy commands from LARAVEL-CLOUD.md. `php artisan migrate --force` creates the schema. This pull request adds no migrations.
2. Attach an empty MySQL database, a cache and a private bucket.
3. Set the variables above, then the rest from `.env.production.example`.
4. Add the worker cluster and turn the scheduler on, as in LARAVEL-CLOUD.md. Without a worker, site creation, deploys and backups stay queued.
5. Create a test administrator from the environment's **Commands** tab:

   ```
   php artisan lifna:super-admin you@example.com --create --name="Your Name"
   ```

   It creates the account, already verified, prints a random password once, and gives it the admin role. Sign in at `/login` with that address and password, then change the password under Account. If the account already exists the command only adds the admin role and leaves the password alone. To sign up the usual way instead, use `/register` (the link arrives by email, or in the log with `MAIL_MAILER=log`) and run the command without `--create`.

lifna-ui: Composer and npm both pin `v0.2.1`. The build script installs and builds it; there is nothing to do by hand.

## Two ways to test

### Look around with example data

```
php artisan lifna:seed-examples customer@example.com --create
```

Use a separate customer address, not your admin one: admins sign in to the admin dashboard and see the admin version of the sites list, not the customer screens in the designs. `--create` makes the customer account and prints its password once.

Adds three sites to that account (a healthy shared site with domains, backups and deployments, a dedicated site on an example server, and a trial site whose first deployment failed) and one server. The command refuses to run on an install that already has sites or servers of its own, so it cannot run against production.

These are database records only. Every page opens and reads correctly, but nothing runs behind them: a deploy, backup or restore on an example site will queue and fail. Use them to review layout, navigation, themes and states, not behaviour.

### Create and move real sites

Real sites need a machine to run on. On Laravel Cloud that is a Pod.

1. Set `LIFNA_POD_ENABLED=true`, `LIFNA_PROVISIONING_DRIVER=real`, `LIFNA_LOCAL_DOCKER=false`, `LIFNA_POD_ACME_EMAIL`, and the preview's own `LIFNA_POD_JOB_SIGNING_KEY`.
2. Start a fresh Ubuntu 24.04 machine that is not a production Pod. Run `php artisan lifna:pod-register preview-01 --pool=shared`, which prints a one-time enrolment token, and install the lifna-pod agent on that machine with it (see the lifna-pod README). `php artisan lifna:pod-list` shows it once it checks in.
3. Point `*.<test domain>` at the machine's public IP. A site with more than one environment also needs `*.<site>.<test domain>`.
4. Create a site from **New site**, or follow **Move a site here** for a repository site.

`LIFNA_PROVISIONING_DRIVER=mock` with `LIFNA_POD_ENABLED=false` is the alternative when no test machine is available. (With Pods on and none enrolled, setup fails honestly with "Environment has no provisioned container".) Site creation, deploys and backups then report success without running anything. It is useful for walking the journeys end to end, and it must never be set on an install customers use.

## Browser journeys

```
npm install --no-save playwright && npx playwright install chromium
BASE_URL=https://<preview address> JOURNEY_EMAIL=you@example.com JOURNEY_PASSWORD=... node tests/browser/journeys.mjs
```

Read-only as written. `JOURNEY_WRITES=1` also registers an address, adds and removes a domain and a variable, takes a backup and creates a site, so only add it on a preview. `JOURNEY_SHARED_SITE` and `JOURNEY_DEDICATED_SITE` choose which sites the site journeys use. `JOURNEY_SCHEME=dark` runs everything with the system theme set to dark.

## What a preview cannot show

- The browser shell, which needs the shell broker beside the containers.
- Release builds (`LIFNA_ARTIFACT_DEPLOYS`), which need Docker on the core host.
- GitHub push deploys and pull request previews, unless a test GitHub App points its webhook at the preview.
- Stripe webhooks, unless a test-mode webhook endpoint points at the preview.
