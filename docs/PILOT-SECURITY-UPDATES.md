# Security updates — automated Drupal security updates

This feature was called "Lifna Pilot" until December 2026. It was renamed to **Security updates** so it isn't confused with the separate Lifna Pilot product, which reads Lifna through the Pilot API (`docs/pilot-api.md`). Class and table names (`PilotTask`, `pilot_tasks`) still use the old name. New runs use `lifna/security/…` branches instead of `pilot/security/…`, because Lifna Pilot opens its own `pilot/…` branches.

## Legacy audit and replacement

The retired workflow used `SecurityUpdateRun`, `SecurityUpdatePackage`, and `SecurityUpdateApproval`, a weekly command/job, `SecurityUpdateService`, two review views, a mail notification, and provisioning helpers. It discovered general Drupal updates, asked a customer to select packages, built an update environment, and could merge and deploy after approval. It did not preserve Composer advisory identities, model CI checks, abstract repository reviews, or provide a reusable Pilot event/task history. Its production merge path was contrary to Pilot's prepare-only safety boundary.

Pilot retains the generic `SiteProvisioningService`, environment/build pipeline, GitHub OAuth credentials, Laravel notifications, authorization policies, and environment health checks. The supported routes now expose only Pilot audit, settings, task, and review information; there is no Pilot merge or production-deploy action. The legacy tables remain untouched for upgrade/history compatibility but are not written by Pilot and can be archived in a later data-retention migration.

## Architecture

`SecurityAudit` stores every attempt and its structured Composer result. `SecurityFinding` provides the advisory identity, with a database uniqueness constraint over site, package, advisory and installed version. A generic `PilotTask` owns execution state, repository details, temporary environment, review link, CI state, and bounded repair counter. `PilotValidationResult` stores local and repository checks individually. `PilotEvent` is the reusable activity and audit feed for all current and future Pilot task types.

Repository operations use `RepositoryProvider`. `LifnaGitRepositoryProvider` and `GitHubRepositoryProvider` share branch semantics; the configured site repository is authoritative. GitHub uses the existing scoped encrypted site/user credential and creates one idempotent pull request. Additional providers implement the interface and are selected in `RepositoryProviderFactory`; workflow code must not branch on provider-specific APIs.

## Nightly lifecycle

At 03:00 the scheduler queues one unique audit job for each active, paid/exempt site with `pilot_security_updates_enabled`. The job audits the current production/default-branch checkout with `composer audit --format=json --no-interaction`. Composer's advisory exit codes (1–3) are accepted only when stdout is valid JSON; stderr warnings are kept apart from the report. For GitHub sites, advisories that are already fixed on the default branch (for example a merged Pilot PR waiting for a manual production deploy) are recorded but do not start another run. Invalid output or execution failure creates a failed audit, never a secure result.

New advisory identities create exactly one security finding and one `security_update` Pilot task, then queue a unique preparation job. Pilot creates/reuses `pilot/security/<package>-<advisory>` from the default branch, applies only the affected package (`drupal/core-recommended` moves its scaffold/project-message companions), commits lock-file changes, pushes, and creates/reuses a seven-day `security-<task>` environment using the normal site runtime.

After the targeted update, Pilot audits the preview again. Advisories for other packages that no other open run handles are added to this run when a normal update fixes them; anything harder is left for its own run. When the targeted update leaves the advisory in place because only a newer major version fixes it, Pilot first updates the packages that require it (for example drupal/smtp 1.6 allows phpmailer 7) without touching composer.json. Only if that does not clear the advisory does it raise the constraint itself (`composer require <package>:^<major>.0 --no-update`, which adds a root requirement for a transitive package) and updates again with all dependencies. If another package pins the old major, the run stops in `needs_review` with `composer why-not` output. Drupal core majors are never upgraded automatically. A successful major upgrade is recorded as a `major_upgrade` validation, flagged in the PR title and body, the ready email and the run page, and never auto-merged.

## State machine and retries

The explicit enum permits `detected → planning → branch_created → update_applied → environment_building → testing → ci_pending → ready_for_review → resolved`. Terminal/exception exits are `needs_review`, `failed`, `cancelled`, and `superseded`. Invalid skips throw; same-state transitions are retry-safe. Unique queue jobs, `firstOrCreate`, stable branch/environment names, unique database identities, and idempotent PR lookup prevent duplicate workers, findings, branches, environments, reviews and notifications.

Automatic repair is bounded at three recorded attempts. Failures preserve validation output and emit structured application logs/events. At the limit, the task becomes `needs_review` and the administrator receives evidence. Operators can inspect the audit failure, task state, repair count, validation rows and chronological Pilot events to identify a stuck task.

## Validation and CI

The temporary environment runs targeted Composer update, Composer validation, Drupal bootstrap, database-update status and HTTP health checks. Project-specific build commands continue to run through Lifna's existing environment pipeline. After production data is copied in, Pilot snapshots `drush config:status`, runs `drush updb`, and snapshots again. A failed `updb`, or updates still pending afterwards, sends the task to `needs_review`. Config that the database updates changed is exported (only those items, so existing production drift stays out) into the site's config sync directory and committed to the PR, because deploys run `updb` then `cim` and would otherwise revert it. When updates changed config, the PR is never auto-merged; it waits for a person. Once local validation passes, GitHub receives an idempotent PR containing advisory, validation, environment, no-deployment and rollback sections, so `pull_request` workflows run before any merge decision. The task then waits in `ci_pending`, polling check runs every two minutes for up to six hours; the wait is bounded by time, not queue attempts. Check runs are stored individually. Failed checks (anything other than success, neutral or skipped) move the task straight to `needs_review` without rebuilding. If no checks appear within five minutes, CI is recorded as not configured and the PR waits for a person. When every check passes, Pilot merges the PR; if branch protection blocks the merge, the task stays ready for review and the owner is notified. Pilot never modifies CI configuration.

## Customer controls, notifications and cleanup

Pilot Security Updates defaults on for every hosted site and is included independently of plan price. Customers with `SitePolicy::update` permission can disable it in Site Settings. Disabled sites are excluded by the scheduler and the job rechecks the flag before any repository or environment operation. Enable/disable changes are events. Notifications are limited to ready-for-review and needs-review states, and `notified_at` prevents duplicates.

Pilot environments record a seven-day expiry. Cleanup workers can select expired tasks and call the existing `EnvironmentService`; this deliberately reuses normal soft-delete/container cleanup. Production is never merged or deployed by this workflow. Future autonomy should be a separate approval/execution policy after `ready_for_review`, not a relaxation of validation transitions.

## Extending Pilot

Future performance, reliability, maintenance, Jira or Figma workflows should create a new `PilotTask.type`, use the same state/event/validation records, and supply task-specific planning and validation jobs. Reuse repository providers, environment creation, notifications, unique job keys and the transition method rather than adding parallel workflow tables or arbitrary status strings.
