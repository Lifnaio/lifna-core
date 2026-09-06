# Grouped Pilot security updates

Each audit creates at most one preparation task, branch, PR and environment for its uncovered advisories. Findings already attached to an unresolved task are not dispatched again. Cancelled legacy findings remain eligible for a new grouped run.

Preparation briefly runs the environment to update Composer dependencies and validate Drupal. It stops the container after success, failure or while waiting for repository CI. The ready notification and review page describe the preview as inactive. Users can review and merge the PR without starting it, or choose **Start preview** in Lifna. Starting a preview uses the existing site update policy and records an Action. Environments use manual deploy mode, so push webhooks cannot automatically start them. Paused environments have no public Traefik route.

## Existing per-advisory previews

Deployment drains the queue workers, then runs `lifna:deactivate-legacy-pilot` after migrations. The normal deployment flow restarts the workers afterwards. Cleanup selects security tasks without a grouped audit ID and:

- Cancels unfinished legacy tasks so queued preparation jobs cannot recreate them.
- Stops their matching update environments and records their paused status and manual deploy mode.
- Closes only matching unmerged GitHub PRs. Already closed or merged PRs are left alone.
- Retains branches, environment records, volumes, and the audit history. The expiry cleanup skips these retired previews.

Each successful task receives a `legacy_deactivated` event. Re-running the command skips completed cleanup and retries failures. A repository/branch mismatch, missing credentials, or stop failure is reported and returns a failing exit code. Production environments are never stopped by this cleanup.

A rollback does not reopen closed PRs or restart retired environments. The paused-status migration maps paused environments to suspended if rolled back.

## Updates already fixed on the default branch

An authenticated GitHub push to the site's configured default branch queues reconciliation independently of its deployment gate. The worker reads the current branch SHA (so delayed webhooks do not use stale payloads), fetches that revision's Composer lock file, and runs an isolated Composer audit with plugins and scripts disabled. It never creates or starts a preview. The audit includes development dependencies and uses the Drupal and Packagist advisory repositories. Custom private advisory feeds are not supported by this check.

A task is closed only when none of its recorded advisories (or matching CVEs) remain. Partial fixes leave the entire grouped PR open. Before cleanup, the worker verifies that the branch still points to the audited SHA and acquires the task lock shared with preparation and manual startup. A changed SHA, unavailable audit, unreadable lock file, or busy task causes a retry. Missing credentials or an oversized GitHub contents response also leave the PR open.

Cleanup pauses the matching update environment, closes the recorded PR, and records the verified commit in the Pilot history. Ready tasks become resolved; unfinished tasks become superseded. Branches and data are retained rather than deleted; the normal preview expiry policy still applies to these grouped runs. Already closed or merged PRs are handled idempotently. This records resolution in source control, not a claim that production has deployed the fix. Existing production audits continue to report the deployed revision.

Global update concurrency limits and CPU monitoring are separate follow-up work.
