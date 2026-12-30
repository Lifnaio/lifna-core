# Testing a pull request on a preview install

There are two kinds of preview. A **demo preview** runs on demonstration data with every outside service simulated: no servers, no Git, no email, no paid APIs, no real payments. It can sleep when nobody is using it. This is the one to use for reviewing the app. A **full preview** talks to a real test Pod, for testing provisioning itself; it is described further down.

Lifna Pilot is a separate application and is not covered here. Its security update screens inside Cloud are part of the demo data.

## Demo preview on Laravel Cloud

### What demo mode does

Demo mode is on when `LIFNA_DEMO_ENABLED=true` and `APP_ENV` is anything except `production`. With `APP_ENV=production` it is off whatever the variable says, and both demo commands refuse to run.

When it is on, the app:

- simulates every site, server and Git operation (the mock provisioning driver), whatever `LIFNA_PROVISIONING_DRIVER` says;
- writes email to the log instead of sending it, keeps backups on its own disk, drops every Stripe key, live or test, so payments are simulated, turns off GitHub sign-in and the AI provider, and fails any other outgoing HTTP call straight away;
- registers no scheduled tasks, so `php artisan schedule:list` is empty and Laravel Cloud has nothing to wake the environment for;
- runs queued work right after the response that started it, so the page shows the operation in progress and then finished, with no worker process;
- pauses page polling while the tab is hidden, or after ten minutes without mouse, keyboard or touch, and resumes on the next interaction;
- sends anyone who is not signed in to the sign-in page (sign-in, password reset, terms, privacy and team invitations stay reachable), closes public sign-up unless `LIFNA_DEMO_REGISTRATION=true`, serves `robots.txt` with `Disallow: /`, and sends `X-Robots-Tag: noindex, nofollow, noarchive` on every response;
- signs test accounts into their team, where the example sites are.

Nothing in the application or in GitHub Actions creates, deploys or wakes a Laravel Cloud environment. The repository's only workflows run CI on pull requests and deploy production to Hetzner from a published release.

### Preview automation settings

Environment you generate previews from › **Settings › Preview environments** › your automation:

| Setting | Value | Why |
| --- | --- | --- |
| **Auto-deploy on creation** | Off | You start each preview's first deployment by hand. |
| **Delete on merge or close** | Your choice | Deleting also deletes the preview's database and its test data. |
| Compute | **Create new and scale to zero** | |
| Database | **Create new and scale to zero** (Laravel MySQL Flex) | Never **Share with the target environment**: the demo commands refuse a database that already has accounts, but a shared database would still be the target's data. |
| Cache | **No cache** | Cache and sessions use the database below, so there is one less resource to wake. **Create new and scale to zero** (Valkey) also works if you prefer it; then set `CACHE_STORE` and `SESSION_DRIVER` to `redis`. |
| Object storage | **No object storage** | Demo mode keeps backups on the app disk. |
| WebSockets | **No WebSockets** | Lifna does not use them. |
| HTTP basic authentication | On, if your plan has it | Stops bots and link previews from waking a sleeping preview. Testers enter `admin` and this password, then sign in to Lifna. |
| Error monitoring | Disabled | |

Push to deploy: previews copy it from the target environment. To keep every deploy manual, turn it off on the target environment if that is not production, or on each preview under its own settings once it exists.

### Deployment settings (each preview, **Settings › Deployments**)

| Field | Value |
| --- | --- |
| Build command | `bash scripts/laravel-cloud-build.sh` |
| Deploy commands | `php artisan migrate --force` |
| Initial deploy commands | `php artisan lifna:demo:seed --if-enabled` |
| Post-deploy commands | none |

`lifna:demo:seed --if-enabled` seeds only an empty install and keeps existing data on every later run, so it is also safe as a second line under **Deploy commands** if your Laravel Cloud plan does not show an initial deploy field. With demo mode off, or `APP_ENV=production`, it prints "Demo data skipped" and exits successfully, so a misconfigured preview deploys empty instead of failing.

### Compute (each preview's App cluster on the infrastructure canvas)

- **Scale to zero**: on.
- **Scheduler**: off. Demo mode registers no tasks anyway.
- No worker cluster, no background processes, no managed queue.

Database: Laravel MySQL Flex with scale to zero on, idle timeout 5 minutes. Without polling, a schedule or a worker holding a connection, the database sleeps once testers stop.

### Environment variables (the automation's own set; previews do not inherit the target's)

| Variable | Value |
| --- | --- |
| `APP_KEY` | Prefilled by Laravel Cloud |
| `APP_ENV` | `preview` (never `production`) |
| `APP_DEBUG` | `false` |
| `APP_URL` | The preview's address, once Laravel Cloud assigns it |
| `LIFNA_DEMO_ENABLED` | `true` |
| `LIFNA_DEMO_PASSWORD` | A secret of 16+ characters, shared by every test account. Leave unset to give each account its own random password, printed once in the deploy log |
| `LIFNA_DEMO_REGISTRATION` | `false` (`true` only while testing sign-up) |
| `LIFNA_DEMO_EMAIL_DOMAIN` | `demo.lifna.test` |
| `LIFNA_DEMO_TWO_FACTOR` | `false` (the default). Demo mode skips the authenticator requirement so testers can switch between accounts, whatever `LIFNA_TWO_FACTOR_REQUIRED` says. Set `true` to test the two-factor journey |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` | Optional, to test push notifications on real devices. A pair made only for this preview with `php artisan lifna:push-keys`. See [PUSH-NOTIFICATIONS.md](PUSH-NOTIFICATIONS.md#testing-on-a-demo-preview) |
| `LIFNA_POD_ENABLED` | `true` (servers and dedicated hosting are simulated) |
| `LIFNA_LOCAL_DOCKER` | `false` |
| `CACHE_STORE` | `database` |
| `SESSION_DRIVER` | `database` |
| `QUEUE_CONNECTION` | `database` (demo mode forces this anyway) |
| `MAIL_MAILER` | `log` (forced anyway) |
| `LOG_LEVEL` | `info` |
| `STRIPE_KEY`, `STRIPE_SECRET` | Leave unset. Demo mode ignores them |
| `LIFNA_DOMAIN`, `LIFNA_POD_DOMAIN` | `lifna.test` (never `lifna.io` or `lifna.site`) |

Leave everything else unset: no GitHub App, Bunny, Hetzner, DigitalOcean, OVHcloud, Resend, OpenAI or New Relic credentials, and no production signing or encryption keys.

### First deployment

1. Open the pull request's preview and click **Deploy**.
2. The deploy log shows the test accounts. Sign in at `/login`.

### Test accounts

| Role | Email | What they see |
| --- | --- | --- |
| Billing | `billing@demo.lifna.test` | Eleven workspaces, one for each plan and billing state. See [below](#billing-scenarios) |
| Owner | `owner@demo.lifna.test` | Meridian Studio team, still on the older per-site plan: six sites (shared, dedicated, new, trial, building), a dedicated server, billing with a card on file, members, invitations |
| Team admin | `admin@demo.lifna.test` | Same team, admin role |
| Developer | `developer@demo.lifna.test` | Same team, can deploy but not manage billing or members |
| Viewer | `viewer@demo.lifna.test` | Same team, read only |
| New customer | `new@demo.lifna.test` | No sites: the first-visit welcome |
| Agency | `agency@demo.lifna.test` | Lantern Digital agency and a client |
| Agency client | `client@demo.lifna.test` | Upland Rambles, managed by the agency |
| Lifna support | `support@demo.lifna.test` | Lifna admin screens and the support ticket |

With `LIFNA_DEMO_PASSWORD` set, every account uses it. The example sites cover the approved designs: healthy and failing deployments, a deployment waiting for release, preview and test environments, inherited and overridden variables, domains (verified and pending), backups with restore points, security findings and Pilot tasks, monitoring with errors, a site with no data yet, a trial and a site still being set up.

### Billing scenarios

Sign in as `billing@demo.lifna.test` and switch workspace from the menu at the top of the sidebar. Payments are simulated: no card is asked for and nothing reaches Stripe.

| Workspace | What it shows |
| --- | --- |
| Personal (Nadia Frost) | Personal workspace on Starter, using its one server |
| Harbour Lane Studio | Professional, three of five servers, six sites on one of them, one server through Lifna and two of the customer's own |
| Larkspur Digital | Agency, seven of fifteen servers across three suppliers |
| Tidewell Pottery | Starter, full. Try **Add server** to see the allowance page, then move up |
| Quayside Collective | On trial with nine days left. Try starting a plan, once with the declined card |
| Moss and Fern | Trial ended three days ago, still inside the grace period |
| Copperline Cycles | Payment failed three days ago. Pay it from **Manage payment** |
| Ridgeway Theatre | Payment failed twenty days ago, so changes are paused |
| Oakhurst Primary | Payment failed and was then paid |
| Bellwether Books | Cancelled, running until the end of the paid month |
| Silverbirch Lodges | Ended, changes paused |

To try moving a server, open Harbour Lane Studio's **Servers**, then **Move to a new owner** in a server's menu. Larkspur Digital has room. For **Someone else**, use `owner@demo.lifna.test`: a demo sends no email, so the page shows the link that account would get.

For the older per-site plan and the move to a workspace plan, sign in as `support@demo.lifna.test` and open **Billing › Older per-site plans**. Meridian Studio is ready to move once its agreement is recorded. Upland Rambles needs a server first. After opening a move, sign in as `owner@demo.lifna.test` and start a plan to finish it.

### Reset

From the preview's **Commands** tab:

```
php artisan lifna:demo:reset --force
```

It deletes everything testers changed and seeds the demo data again. It refuses when demo mode is off and when `APP_ENV=production`. Without `--force` it asks you to type the preview's host name, which Laravel Cloud's non-interactive Commands tab cannot do, so `--force` is needed there.

### Try first-time onboarding again

```
php artisan lifna:demo:replay-onboarding
```

Empties only `new@` (its sites and servers) so signing in as it starts onboarding from an empty workspace. Everything else stays. In a demo, "A demo server" joins at once and no enrolment token is issued, so no real machine can connect.

### What a demo preview does not show

- Real provisioning, Git pushes, the browser shell and release builds: all simulated.
- Emails: written to the environment's **Logs**, not delivered.
- Files from exports and backups live on the app disk, which Laravel Cloud wipes on each deploy and when the environment sleeps.

## Full preview with a real test Pod

The rest of this page is for testing provisioning against a real machine. Read [LARAVEL-CLOUD.md](LARAVEL-CLOUD.md) first: build command, compute and the full variable list are the same and are not repeated here.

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
| `LIFNA_HETZNER_API_TOKEN`, `LIFNA_DIGITALOCEAN_API_TOKEN`, `LIFNA_OVHCLOUD_CLIENT_SECRET` | Unset, or a token for a separate test project | With production's token "Add a server" orders real machines in the production project. |
| GitHub App and webhooks, Stripe webhooks | Leave pointing at production | The preview does not need them to create sites from a starter. Repository sites need a test GitHub App. |
| Mail | `MAIL_MAILER=log`, or a Resend test key | Sign-up links then appear in the log instead of reaching real inboxes. |

Do not import a production database dump into a preview.

## Deploy

1. Create the environment from the pull request branch with the build and deploy commands from LARAVEL-CLOUD.md. `php artisan migrate --force` creates the schema. This pull request adds four migrations, each with a working rollback.
2. Attach an empty MySQL database, a cache and a private bucket.
3. Set the variables above, then the rest from `.env.production.example`.
4. Add the worker cluster and turn the scheduler on, as in LARAVEL-CLOUD.md. Without a worker, site creation, deploys and backups stay queued.
5. Create a test administrator from the environment's **Commands** tab:

   ```
   php artisan lifna:super-admin you@example.com --create --name="Your Name"
   ```

   It creates the account, already verified, prints a random password once, and gives it the admin role. Sign in at `/login` with that address and password, then change the password under Account. If the account already exists the command only adds the admin role and leaves the password alone. To sign up the usual way instead, use `/register` (the link arrives by email, or in the log with `MAIL_MAILER=log`) and run the command without `--create`.

lifna-ui: Composer and npm both pin `v0.3.0`. The build script installs and builds it; there is nothing to do by hand.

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
4. Create a site from **New site**, or follow **Migrate a site** for a repository site.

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
