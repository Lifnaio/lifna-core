<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Control-plane snapshot runs first so application state is recoverable independently.
Schedule::command('lifna:backup-control-plane')->dailyAt('01:30')->withoutOverlapping();

// Daily automated backups at 2 AM
Schedule::command('lifna:backup-sites')->dailyAt('02:00')->withoutOverlapping();

// Mirror local backup archives to off-host Object Storage after the backup window
Schedule::command('lifna:sync-backups-offsite')->hourly()->withoutOverlapping();

// Pilot audits nightly; unique jobs and finding constraints make retries safe.
Schedule::command('lifna:security-updates')->dailyAt('03:00')->withoutOverlapping()->onOneServer();
Schedule::command('lifna:cleanup-pilot-environments')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Catches merged pull requests whose GitHub webhook never arrived, so their test sites still go.
Schedule::command('lifna:cleanup-merged-previews')->hourlyAt(20)->withoutOverlapping()->onOneServer();

// Hourly usage collection — keeps the storage panel fresh enough that the
// "Measured X ago" label is at most ~1 hour stale on its own.
// withoutOverlapping prevents pile-up if a previous run is still measuring
// (real-driver mode shells out to docker per env, so a slow host could spill).
Schedule::command('lifna:collect-usage')->hourly()->withoutOverlapping();

// Monthly payout calculation — 1st of each month at 6 AM
Schedule::command('lifna:process-payouts')->monthlyOn(1, '06:00')->withoutOverlapping();

// Process pending deletions daily at 4 AM
Schedule::command('lifna:process-deletions')->dailyAt('04:00')->withoutOverlapping();

// Drop tenant error events and issues past LIFNA_ERROR_TRACKING_RETENTION_DAYS.
Schedule::command('model:prune', ['--model' => [App\Models\ErrorEvent::class, App\Models\ErrorIssue::class]])->dailyAt('04:30')->withoutOverlapping()->onOneServer();

// Purge expired data export files after their short download window
Schedule::command('lifna:expire-exports')->hourly()->withoutOverlapping();

// Auto-clean actions left running by killed workers (every 5 minutes). Keep the
// window longer than queue job timeouts so legitimate long deploy/sync steps
// are not marked failed just because a child process is quiet.
Schedule::command('lifna:sweep-stale-actions --minutes=35')->everyFiveMinutes()->withoutOverlapping();

// Refresh tenant health so installed sites stop showing stale installer state.
Schedule::command('lifna:check-environment-health')->everyFiveMinutes()->withoutOverlapping();

// Run Drupal cron on every production environment every 15 minutes
Schedule::command('lifna:run-drupal-cron')->everyFifteenMinutes()->withoutOverlapping();

// Email site owners whose trial ends in 7 days, then again 1 day before
Schedule::command('lifna:notify-trial-ending')->dailyAt('08:00')->withoutOverlapping();

// Re-check DNS on sites with pending custom domains every 30 minutes
Schedule::command('lifna:verify-domains')->everyThirtyMinutes()->withoutOverlapping();

// Catch live-domain redirect loops or broken CDN/origin state after domain sync.
Schedule::command('lifna:smoke-check-domains')->everyThirtyMinutes()->withoutOverlapping();

// Regenerate tenant routes and warm HTTPS hosts so Traefik issues/renews certs
Schedule::command('lifna:ensure-certificates --dispatch')->everyThirtyMinutes()->withoutOverlapping();

// Clean up stale Docker tenants and remove dead routes
Schedule::command('lifna:cleanup-tenants')->hourly()->withoutOverlapping();

// Advance failed-payment grace ladder daily at 1 AM
Schedule::command('lifna:enforce-billing-states')->dailyAt('01:00')->withoutOverlapping();

// Expire release artifacts beyond the rollback policy; live and in-flight releases are kept
Schedule::command('lifna:prune-releases')->dailyAt('04:30')->withoutOverlapping()->onOneServer();

// Pod heartbeats arrive every 30 seconds; flag Pods that stop reporting. No-op until a Pod enrols.
Schedule::command('lifna:mark-stale-pods')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('lifna:sweep-pod-jobs')->everyMinute()->withoutOverlapping()->onOneServer();

// Recover from crashed build workers and remove leftover build workspaces
Schedule::command('lifna:reap-release-builds')->everyTenMinutes()->withoutOverlapping()->onOneServer();
