# Lifna Pilot — automated Drupal security updates

## Legacy audit and replacement

The retired workflow used `SecurityUpdateRun`, `SecurityUpdatePackage`, and `SecurityUpdateApproval`, a weekly command/job, `SecurityUpdateService`, two review views, a mail notification, and provisioning helpers. It discovered general Drupal updates, asked a customer to select packages, built an update environment, and could merge and deploy after approval. It did not preserve Composer advisory identities, model CI checks, abstract repository reviews, or provide a reusable Pilot event/task history. Its production merge path was contrary to Pilot's prepare-only safety boundary.

Pilot retains the generic `SiteProvisioningService`, environment/build pipeline, GitHub OAuth credentials, Laravel notifications, authorization policies, and environment health checks. The supported routes now expose only Pilot audit, settings, task, and review information; there is no Pilot merge or production-deploy action. The legacy tables remain untouched for upgrade/history compatibility but are not written by Pilot and can be archived in a later data-retention migration.

## Architecture

`SecurityAudit` stores every attempt and its structured Composer result. `SecurityFinding` provides the advisory identity, with a database uniqueness constraint over site, package, advisory and installed version. A generic `PilotTask` owns execution state, repository details, temporary environment, review link, CI state, and bounded repair counter. `PilotValidationResult` stores local and repository checks individually. `PilotEvent` is the reusable activity and audit feed for all current and future Pilot task types.

Repository operations use `RepositoryProvider`. `LifnaGitRepositoryProvider` and `GitHubRepositoryProvider` share branch semantics; the configured site repository is authoritative. GitHub uses the existing scoped encrypted site/user credential and creates one idempotent pull request. Additional providers implement the interface and are selected in `RepositoryProviderFactory`; workflow code must not branch on provider-specific APIs.

## Nightly lifecycle

At 03:00 the scheduler queues one unique audit job for each active, paid/exempt site with `pilot_security_updates_enabled`. The job audits the current production/default-branch checkout with `composer audit --format=json --no-interaction`. Composer's advisory exit code is accepted only when stdout is valid JSON. Invalid output or execution failure creates a failed audit, never a secure result.

New advisory identities create exactly one security finding and one `security_update` Pilot task, then queue a unique preparation job. Pilot creates/reuses `pilot/security/<package>-<advisory>` from the default branch, applies only the affected package (`drupal/core-recommended` moves its scaffold/project-message companions), commits lock-file changes, pushes, and creates/reuses a seven-day `security-<task>` environment using the normal site runtime.

## State machine and retries

The explicit enum permits `detected → planning → branch_created → update_applied → environment_building → testing → ci_pending → ready_for_review → resolved`. Terminal/exception exits are `needs_review`, `failed`, `cancelled`, and `superseded`. Invalid skips throw; same-state transitions are retry-safe. Unique queue jobs, `firstOrCreate`, stable branch/environment names, unique database identities, and idempotent PR lookup prevent duplicate workers, findings, branches, environments, reviews and notifications.

Automatic repair is bounded at three recorded attempts. Failures preserve validation output and emit structured application logs/events. At the limit, the task becomes `needs_review` and the administrator receives evidence. Operators can inspect the audit failure, task state, repair count, validation rows and chronological Pilot events to identify a stuck task.

## Validation and CI

The temporary environment runs targeted Composer update, Composer validation, Drupal bootstrap, database-update status and HTTP health checks. Project-specific build commands continue to run through Lifna's existing environment pipeline. GitHub check runs are stored individually. Required pending checks leave the task in `ci_pending`; failed required checks cannot become ready and Pilot never modifies CI configuration. Once local validation and required CI pass, GitHub receives an idempotent PR containing advisory, validation, environment, no-deployment and rollback sections.

## Customer controls, notifications and cleanup

Pilot Security Updates defaults on for every hosted site and is included independently of plan price. Customers with `SitePolicy::update` permission can disable it in Site Settings. Disabled sites are excluded by the scheduler and the job rechecks the flag before any repository or environment operation. Enable/disable changes are events. Notifications are limited to ready-for-review and needs-review states, and `notified_at` prevents duplicates.

Pilot environments record a seven-day expiry. Cleanup workers can select expired tasks and call the existing `EnvironmentService`; this deliberately reuses normal soft-delete/container cleanup. Production is never merged or deployed by this workflow. Future autonomy should be a separate approval/execution policy after `ready_for_review`, not a relaxation of validation transitions.

## Extending Pilot

Future performance, reliability, maintenance, Jira or Figma workflows should create a new `PilotTask.type`, use the same state/event/validation records, and supply task-specific planning and validation jobs. Reuse repository providers, environment creation, notifications, unique job keys and the transition method rather than adding parallel workflow tables or arbitrary status strings.
