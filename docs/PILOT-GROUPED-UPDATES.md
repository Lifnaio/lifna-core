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

Global update concurrency limits and CPU monitoring are separate follow-up work.
