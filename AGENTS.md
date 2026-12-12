# Lifna — Codex context

Always-loaded essentials. If `.Codex/agents/lifna.md` exists, delegate non-trivial work there.

## Stack

Laravel 11 · PHP 8.3 · MySQL 8 · Pest tests · Tailwind 3 (built by Vite) · Stripe/Cashier · Spatie Permission.

Lifna is a managed Drupal hosting platform. Tenant Drupal sites run as Docker containers on `lifna-net`, one per environment.

## Local dev: DDEV only

There is no host PHP/Composer/Node. Use:

- `ddev artisan <…>` — never `php artisan`
- `ddev composer <…>` / `ddev npm <…>`
- `ddev artisan test` — Pest suite
- `ddev exec <…>` for arbitrary commands
- `ddev mysql` for the DB shell
- Mailpit catches all mail at `https://lifna.ddev.site:8026`
- `ddev restart` after editing `.ddev/config.yaml`
- CSS is built by the `assets` daemon (`vite build --watch`) into `public/build`; there is no Tailwind CDN script, so a class must appear in full in a Blade, JS or PHP file to be generated (no `bg-{{ $colour }}-100`)

DDEV mounts the host docker socket into the web container, so Lifna spawns tenant Drupal containers as siblings on the host's `lifna-net` network. The shell-broker runs as a `web_extra_daemons` entry in the same web container.

`LIFNA_PROVISIONING_DRIVER=real` even locally — Mock is for tests, not general dev.

## Production: Hetzner

Bootstrapped by `scripts/deploy-hetzner.sh`. Laravel runs under nginx + php-fpm, supervisor runs `queue:work`, Traefik fronts tenant containers + the shell-broker. Backups go to Hetzner Object Storage via the `s3` filesystem driver.

## Four-corners rule for new config

Adding an env var or service? Update **all four**:

1. `config/lifna.php`
2. `.env.example`
3. `.env.production.example`
4. `.ddev/config.yaml` `web_environment:`

Long-running processes go in `.ddev/config.yaml` `web_extra_daemons` (local) **and** `scripts/deploy-hetzner.sh` or `docker/traefik/docker-compose.production.yml` (prod).

## Conventions

- **Business logic in services** (`app/Services/`), not controllers. Controllers validate, authorize, delegate, render.
- **Secrets at rest**: `Crypt::encryptString` with a `getXxxDecrypted()` getter. Never store plain.
- **Soft deletes** on `Site`, `Environment`, `User`. Don't hard-delete.
- **GDPR**: personal-data ops flow through `ConsentRecord` / `DeletionRequest` / `DataExportRequest`.
- **Action recording**: user-initiated/long ops open an `Action` via `ActionRecorder::start(...)`. New types need a label in `Action::getTypeLabelAttribute()`.
- **Authorization**: `SitePolicy::view` / `update` / `deploy`. Reuse — don't bypass.
- **Provisioning is abstracted**: `SiteProvisioningService` (abstract) + `RealSiteProvisioningService` + `MockSiteProvisioningService`. New abstract methods → all three.
- **Tenant Drupal config**: `SiteSettingsGenerator` writes `web/sites/default/lifna.settings.php`; `RealSiteProvisioningService::writeLifnaSettings()` ships it into the container; the runner image's `entrypoint.sh` includes it.
- **Container naming**: `lifna-{site_slug}-{env_slug}`; volumes `…-data`; sidecars `lifna-{site_slug}-{redis|db}`. Address via `SiteProvisioningService::containerNameFor($env)`.
- **Manual deploy gate**: prod envs default `deploy_mode=manual` — auto-triggered deploys queue. User-triggered always run. Env var changes on manual envs stage to `pending_env_vars`.
- **Env var inheritance**: site → parent env chain → self. Use `Environment::resolvedEnvVars()` when injecting into containers.

## Migrations

- Naming: `YYYY_MM_DD_HHMMSS_short_imperative.php` matching the existing series
- One concept per migration
- Working `down()` always
- Enum changes: raw `DB::statement('ALTER TABLE … MODIFY …')` — Laravel's schema builder can't widen enums
- After editing: `ddev artisan migrate`

## Tests

Pest. Lives in `tests/Feature/`.

- **Always create or update tests for new behaviour.** New endpoint, service method, model accessor, migration column → test.
- **Always `ddev artisan test` before claiming done.** If you can't, say so explicitly.
- Match existing style: `test('description', function () { … })`, factories for setup, `expect(…)->toBe(…)`.

## Coding standards

- Use Laravel Pint with the repository `pint.json` Laravel preset. Run `ddev composer lint` before committing.
- Run Larastan with `ddev composer analyse` for PHP changes.
- Run the full quality gate with `ddev composer check` before any push or PR.
- PSR-12 (4-space indent, opening braces on same line for classes/methods)
- Constructor property promotion (`public function __construct(private readonly Foo $foo) {}`)
- Laravel helpers (`now()`, `config()`, `route()`, `auth()->user()`) over fully-qualified equivalents
- Cases: model methods camelCase, columns snake_case, view files kebab-case.blade.php, route names dot.case
- Comments only for the WHY (hidden constraint, surprising behaviour, workaround). No "what" comments. No multi-paragraph docstrings.
- Tailwind classes inline in Blade — no separate stylesheet
- Iconify icons via `<iconify-icon icon="lucide:foo">`
- Shared UI (tokens, Tailwind preset, `<x-button>`, `<x-card>`, `<x-badge>` etc.) lives in the `lifna-ui` package. Change it there, not by adding a copy under `resources/views/components`

## Workflow

1. Read first. Find the existing pattern; don't invent a parallel one.
2. Branch from `develop` and open feature PRs back to `develop`; release PRs promote `develop` to `main`. Never merge feature work directly into `main`.
3. Wire the four corners for new config.
4. Tests come with the change, not in a follow-up.
5. Before committing or pushing, run `ddev composer check` and ensure Pint, Larastan, and Pest all pass.
6. Run `ddev artisan test` and report the result for any behaviour change. If you can't, say so explicitly.
7. For UI changes, verify in the browser at `https://lifna.ddev.site` — don't claim a feature works without testing it.
8. Exploratory questions ("what should we do about X?") → recommendation + main tradeoff in 2–3 sentences, **ask before building**.
