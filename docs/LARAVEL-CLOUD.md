# Running Lifna core on Laravel Cloud

Laravel Cloud can host the Lifna control plane: dashboard, billing, API, MCP server, queue workers and scheduler. It cannot run tenant Drupal containers. There is no Docker daemon, no SSH to other hosts, and the filesystem is wiped on every deploy and is not shared between replicas.

So a Laravel Cloud instance runs with `LIFNA_LOCAL_DOCKER=false`. Every local `docker` call then fails with `LocalDockerDisabledException`, and the scheduler skips the tasks that drive containers. Hosting customer sites from a Cloud-hosted core needs the Pod work, where Lifna Pods run the containers and core sends them signed jobs.

Hetzner production is unchanged and keeps `LIFNA_LOCAL_DOCKER=true`.

## Environment

Create the environment from the `main` branch of `lifnaio/lifna-core`.

| Setting | Value |
| --- | --- |
| PHP | 8.4 (Laravel 13 supports 8.3 to 8.6, but Lifna is only tested on 8.4) |
| Node | 20 or newer |
| Build command | `bash scripts/laravel-cloud-build.sh` |
| Deploy command | `php artisan migrate --force` |
| Post-deploy command | none |

Don't add `queue:restart`, `storage:link` or `optimize:clear`. Laravel Cloud restarts workers on deploy, and deploy commands don't keep filesystem changes.

The build script runs `composer install`, `npm ci`, `npm run build` and `php artisan optimize`. Laravel Cloud marks the build step "Finished with errors" apparently whenever the build writes to stderr, even though the deploy goes ahead. Composer writes all of its progress there, so the script sends stderr to stdout, and turns off Composer's progress bars and npm's audit and funding notes. It stops at the first command that fails, so a real failure still fails the deploy.

`optimize` also keeps the commit the build came from, read from `.git`. **What's new** and the account menu use it to show the release: the one on GitHub whose tag points at that commit. A build from any other commit says it isn't a numbered release. Leave `LIFNA_APP_VERSION` unset, because a value there always wins and would go stale.

Keep `npm ci` free of warnings too:

- `@lifnaio/ui` comes from the GitHub tarball of a release tag (`…/tar.gz/refs/tags/v0.3.0`), not a `github:` git dependency, so the lockfile carries its integrity hash. `.npmrc` sets `allow-remote=root` because npm 12 refuses URL dependencies otherwise. To move to a newer lifna-ui release, change the tag in the URL, bump Composer to the same version and run `npm install`.
- New dependencies with install scripts need an `allowScripts` entry in `package.json` (`npm install-scripts approve <pkg>` or `deny <pkg>`). Approve ones the build needs, such as `esbuild`, and deny ones that only print messages, such as `core-js-pure`.

`lifnaio/lifna-ui` is a public repository, so Composer installs it without credentials. If it ever becomes private, add `composer config github-oauth.github.com "$LIFNA_UI_COMPOSER_TOKEN"` before `composer install` and store a read-only fine-grained token as a secret.

## Resources

| Resource | Use | Notes |
| --- | --- | --- |
| MySQL 8 database | Lifna's own data | Laravel Cloud injects `DB_*`. Use its scheduled backups in place of `lifna:backup-control-plane`, which the scheduler skips here because there is no database dump tool. In the database cluster's **Backups** › **Settings**, check that backups are on and the retention is at least 7 days: the Dev preset keeps only 1. |
| Valkey cache (Redis-compatible) | Cache, sessions and the queue | Laravel Cloud injects `REDIS_*`. |
| Object storage bucket | `s3` disk: exports, backups, releases | Laravel Cloud injects `AWS_*`. Make it private. |

## Compute

- **App cluster.** Turn **Scale to Zero** off. Lifna takes webhooks from Stripe and GitHub and heartbeats from Pods, and a sleeping environment does not run the self-managed queue worker below. Turn the **Scheduler** toggle on, on this cluster only.
- **Worker cluster.** Add one, set it to stay awake, and give it these three background processes, each with a process count of 1. Each process runs one job at a time, so the second and third keep long background work (backups, release builds, usage checks, Pilot runs) from holding up site setup, restarts and deploys.

  ```
  php artisan queue:work redis --queue=provisioning,deployments,deletions,default --sleep=3 --tries=3 --timeout=1800 --memory=256
  ```

  ```
  php artisan queue:work redis --queue=backups,builds,usage --sleep=3 --tries=3 --timeout=1800 --memory=256
  ```

  ```
  php artisan queue:work redis --queue=security-updates --sleep=3 --tries=3 --timeout=1800 --memory=256
  ```

  Don't run two copies of the first process or add replicas. It is what stops a restart, deploy, sync or restore from running on top of another one for the same environment. A Pod also runs one job at a time, so more processes only help sites on different Pods.

  Set `LIFNA_WORKER_QUEUES` to the first process's `--queue` list. A queued operation uses it to tell the user how many jobs it is waiting behind.

  Use at least 2 GiB of memory for the three. Some jobs run for up to 30 minutes.

  If work seems stuck in the queue, open **Admin › Queue**, or run `php artisan lifna:queue-status` from the **Commands** tab. Both list the jobs workers have taken and the ones waiting, then what each Pod is running. **Stop** on that page takes a waiting job off the queue. A running job stops at its current step on the Pod. If its worker doesn't answer within two minutes, the button becomes **Clear**, for a job whose worker died. A deploy that is already changing a site, a deletion and a Pod's own upgrade can't be stopped. A Pod runs one job at a time, so another worker process only helps work on a different Pod. A job cut off by a deploy stays listed as taken for `REDIS_QUEUE_RETRY_AFTER` seconds, but doesn't hold up a worker.

  Each replica only gets 512 MB of disk per 1 GB of memory, shared by its processes. Backups are checked as they are read from the bucket, so they use none of it. An export is built on the worker's disk, then moved to the backup bucket under `lifna-exports/`, so the disk needs room for the largest database or uploaded-files export. Workers delete temporary files left by a killed job once they are an hour old.

With `LIFNA_LOCAL_DOCKER=false` and `LIFNA_POD_ENABLED=true`, the scheduler still runs every task that reaches sites through their Pod: the nightly security audit at 03:00 UTC (with retries at 06:30, 10:30, 14:30 and 18:30 for sites whose audit failed), Drupal cron every 15 minutes, backups of sites, usage, health checks, and the clean-up of Pilot and merged-preview environments. Only the tasks that need tools on the server itself are skipped: Lifna's own database backup (when no dump tool is installed), off-site copies of local backups, certificate warming, tenant clean-up and release build reaping.

The scheduler shares the app cluster's memory with web requests, and a new run starts every minute even while the last one is still going. So a scheduled task that waits for a Pod should queue a job for each site instead of waiting itself. Health checks and Drupal cron do this on the `usage` queue, which the second worker process takes after backups and builds. Each environment has at most one of each waiting or running, so when a Pod is slow, or the nightly backups are ahead of them, they run less often instead of piling up.

Don't add a Laravel Cloud managed queue yet. Each managed queue serves only one queue name, Flex workers stop jobs after 90 seconds, and creating one sets `QUEUE_CONNECTION=cloud` for every job. Lifna uses eight queue names, and some of its jobs run for 30 minutes.

## Environment variables

Start from `.env.production.example`, then change the values below. Laravel Cloud injects `APP_KEY`, `DB_*`, `REDIS_*` and `AWS_*` once the resources are attached, so leave those out unless you need to override them.

### Set differently on Laravel Cloud

| Variable | Value | Why |
| --- | --- | --- |
| `LIFNA_LOCAL_DOCKER` | `false` | No Docker daemon. Turns off local container calls and the scheduled tasks that need them. |
| `LIFNA_WORKER_QUEUES` | `provisioning,deployments,deletions,default` | The queues the first worker process serves. |
| `LIFNA_POD_JOB_LEASE_SECONDS` | `960` until every Pod runs an agent newer than v0.3.6, then `120` | Agents up to v0.3.6 only report when a step starts, so a backup or restore step over two minutes was recorded as lost while it was still running. |
| `LIFNA_PROVISIONING_DRIVER` | `real` | Keep `real`. `mock` would fake success for customers. |
| `APP_URL` | The Cloud domain until DNS moves, then `https://app.lifna.io` | |
| `CACHE_STORE` | `redis` | |
| `SESSION_DRIVER` | `redis` | |
| `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, `VAPID_SUBJECT` | see [PUSH-NOTIFICATIONS.md](PUSH-NOTIFICATIONS.md) | Push notifications. Without them push is off and everything else works. |
| `QUEUE_CONNECTION` | `redis` | Matches the worker cluster's command. |
| `REDIS_QUEUE_RETRY_AFTER` | `1860` | Must be longer than the worker's `--timeout=1800`. |
| `REDIS_CLIENT` | `phpredis` | Reconnects on the next command after Valkey restarts or wakes from scale-to-zero, and retries with backoff (`REDIS_MAX_RETRIES`, `REDIS_BACKOFF_*`) on phpredis 6+. Predis reports each drop as an exception. |
| `APP_MAINTENANCE_DRIVER` | `cache` | Keeps `php artisan down` consistent across replicas. |
| `REDIS_TIMEOUT` | `5` (default) | Seconds to wait for Valkey to accept a connection, so a cache that doesn't answer fails quickly instead of holding pages until Cloudflare gives up. Raise it if waking from scale-to-zero takes longer. |
| `APP_MAINTENANCE_STORE` | `redis` | |
| `FILESYSTEM_DISK` | `s3` | |
| `LIFNA_RELEASES_DISK` | `s3` | Uses the Cloud bucket. Leave `LIFNA_RELEASES_S3_*` unset. |
| `LIFNA_BACKUP_OFFSITE_DISK` | `s3` | |
| `LIFNA_BACKUPS_ENABLED` | `true` | Needed for backups of sites on Pods, which go straight from the Pod to the bucket. Laravel Cloud backs up Core's own database. |
| `LIFNA_BACKUP_ENCRYPTION_KEY` | `php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'` | Seals every site backup. Keep an offline copy: without it no backup can be read. |
| `LIFNA_ARTIFACT_DEPLOYS` | `false` | Release builds need Docker. |
| `LIFNA_GITHUB_APP_PRIVATE_KEY_BASE64` | `base64 -w0 github-app.pem` | Replaces `LIFNA_GITHUB_APP_PRIVATE_KEY_PATH`, since there is no persistent disk for the PEM file. |

### Leave unset on Laravel Cloud

These only matter on a host that runs tenant containers: `LIFNA_DOCKER_NETWORK`, `LIFNA_RUNNER_IMAGE*`, `LIFNA_DOCKER_BIN`, `LIFNA_REDIS_IMAGE`, `LIFNA_MARIADB_IMAGE`, `LIFNA_SITES_PATH`, `LIFNA_BACKUPS_PATH`, `LIFNA_EXPORTS_PATH`, `LIFNA_GIT_REPO_PATH`, `LIFNA_RELEASE_BUILD_*`, `LIFNA_CONTROL_PLANE_*` and `LIFNA_GITHUB_APP_PRIVATE_KEY_PATH`.

The browser shell (`LIFNA_SHELL_*`) needs the shell broker next to the containers. Leave it unset until Pods run the broker.

### Copy from Hetzner production as they are

Copy `APP_NAME`, `APP_ENV`, `APP_DEBUG`, `APP_TIMEZONE`, `LOG_LEVEL`, the `SESSION_*` cookie settings, `MAIL_*`, `STRIPE_*`, `CASHIER_*`, and every other `LIFNA_*` value from the production `.env`. That includes the domain, pricing, legal, GitHub OAuth and App, Bunny, SMTP, Resend, storage, CLI and MCP settings.

Keep three in step with production when you move traffic over:

- `APP_KEY`. Encrypted secrets in the database (`Crypt::encryptString`) only decrypt with the same key. Override the injected one with production's.
- `LIFNA_BACKUP_ENCRYPTION_KEY` and `LIFNA_RELEASE_SIGNING_KEY`, for the same reason.

## Email (Resend)

Use Laravel Cloud's own Resend integration rather than setting mail variables by hand.

1. In the environment's canvas, click **Add resource** › **Emails**, connect Resend with **Full access**, and pick or create a verified sending domain such as `lifna.io`.
2. Set the sender to `hello@lifna.io` and **Create a new key**. Laravel Cloud injects `RESEND_API_KEY`, `MAIL_MAILER=resend`, `MAIL_FROM_ADDRESS` and `MAIL_FROM_NAME`.
3. Delete any custom `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_ENCRYPTION`, `MAIL_SCHEME`, `MAIL_FROM_*`, `LIFNA_SMTP_PASSWORD` and `LIFNA_RESEND_API_KEY` variables. Custom variables win over injected ones, so a leftover `MAIL_MAILER=smtp` keeps the old setup.
4. Redeploy.

Lifna's own mail then goes through Resend's API. The tenant relay (`LIFNA_SMTP_*`, sent over `smtp.resend.com`) and per-site sender domain setup (`ResendDomainService`) fall back to `RESEND_API_KEY`, so they use the same key. Keep `LIFNA_SMTP_FROM` on a domain verified in that Resend account. Leave `LIFNA_SMTP_PORT` unset (or set it to `2587`): the relay defaults to Resend's port 2587, because Pods on DigitalOcean can't reach 465 or 587.

## Bunny CDN

Set `LIFNA_BUNNY_ENABLED=true` and `LIFNA_BUNNY_API_KEY` (Bunny › Account settings › API key, the account key, not a pull zone or storage key), then redeploy. The site's **CDN** card then shows **Enable Bunny CDN**, which needs billing active on the site. Lifna creates a `lifna-<site>-<id>` pull zone whose origin is the production environment URL.

## Making someone an admin

Sign up with the address first, then run this from the environment's **Commands** tab:

```
php artisan lifna:super-admin someone@example.com
```

It adds the `admin` role and keeps the account's other roles. On a test install with no working mail, add `--create` to make the account in the same step; it prints a random password once. Don't run `db:seed` on a live database to get an admin. With `APP_ENV=production` it only creates the roles and the `ADMIN_EMAIL` account (and needs a strong `ADMIN_PASSWORD`); anywhere else it also creates the demo accounts, which sign in with `password`.

## Before moving production

1. Deploy with a fresh database and check that the dashboard, sign-in, Stripe checkout in test mode and the MCP server work.
2. Point the Stripe and GitHub App webhooks at the Cloud domain only when production moves, not before.
3. Import a production database dump into the Cloud database, with the same `APP_KEY`.
4. Move DNS for `app.lifna.io`, then add it as a custom domain in Laravel Cloud.

Until Pods can run every operation (create, deploy, git, shell), existing customer sites must stay on a host with `LIFNA_LOCAL_DOCKER=true`.

## Serving sites from Pods

Set `LIFNA_POD_ENABLED=true` and `LIFNA_POD_ACME_EMAIL` to the address Let's Encrypt should write to. Each Pod then runs a Traefik router on ports 80 and 443 and gets certificates for its environments. `LIFNA_POD_ROUTER_IMAGE` pins the Traefik version.

Environment hostnames are `<site>.<domain>`, `develop.<site>.<domain>` and `<env>.<site>.<domain>`. Point them at the Pod's public IP in DNS before creating the environment, or the certificate request fails. With a single Pod, a wildcard `*.<domain>` record covers production. A wildcard only matches one label, so a site with more environments also needs `*.<site>.<domain>`.

With more than one Pod, let Lifna manage these records: host `<domain>` in Bunny DNS, set `LIFNA_BUNNY_API_KEY` (Bunny › Account settings › API key) and `LIFNA_POD_DNS=bunny`. Lifna then adds an A record for each environment, pointing at the Pod that runs it, just before the Pod starts it, and removes the record when the environment is deleted. `LIFNA_POD_DNS_TTL` sets the record TTL (300 seconds by default). Records Lifna doesn't manage, such as `app.<domain>`, are left alone.
