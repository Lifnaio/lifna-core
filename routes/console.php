<?php

declare(strict_types=1);

use App\Services\ControlPlaneBackupService;
use App\Services\Demo\DemoMode;
use App\Services\LocalDocker;
use Illuminate\Support\Facades\Schedule;

// A demo install schedules nothing, so an idle preview can scale to zero instead of waking every minute.
// Anything a visitor does there runs when they do it.
if (DemoMode::enabled()) {
    return;
}

// Tasks that drive tenant containers through the host's Docker. Instances without
// local Docker (Laravel Cloud) skip them rather than fail every few minutes.
$usesLocalDocker = static fn (): bool => LocalDocker::enabled();
// Tasks that work through the provisioning layer reach sites on Pods too, so a Pod-only
// instance (Laravel Cloud) must still run them or those sites silently lose the feature.
$servesSites = static fn (): bool => LocalDocker::enabled() || (bool) config('lifna.pod.enabled');

// withoutOverlapping() takes minutes. A deploy can kill a task before it lets go of its lock, and the default
// lock lasts a day, so each one expires after a few missed runs instead of silencing the task until tomorrow.

// Control-plane snapshot runs first so application state is recoverable independently. Skipped
// on a host without local Docker until backups and their storage are set up.
Schedule::command('lifna:backup-control-plane')->dailyAt('01:30')->withoutOverlapping(720)->onOneServer()
    ->when(static fn (): bool => app(ControlPlaneBackupService::class)->takesOwnBackups());

// Daily automated backups at 2 AM. Without local Docker it still backs up sites on Pods.
Schedule::command('lifna:backup-sites')->dailyAt('02:00')->withoutOverlapping(720)->onOneServer()
    ->when(static fn (): bool => LocalDocker::enabled() || (bool) config('lifna.pod.enabled'));

// Mirror local backup archives to off-host Object Storage after the backup window
Schedule::command('lifna:sync-backups-offsite')->hourly()->withoutOverlapping()->when($usesLocalDocker);

// Pilot audits nightly; unique jobs and finding constraints make retries safe.
Schedule::command('lifna:security-updates')->dailyAt('03:00')->withoutOverlapping(720)->onOneServer()->when($servesSites);
// A Pod that was unreachable at 03:00 should not leave its sites unaudited until the next night.
Schedule::command('lifna:security-updates --failed-only')->cron('30 6-18/4 * * *')->withoutOverlapping(120)->onOneServer()->when($servesSites);
Schedule::command('lifna:refresh-end-of-life')->dailyAt('02:45')->withoutOverlapping(720)->onOneServer();
Schedule::command('lifna:cleanup-pilot-environments')->dailyAt('05:00')->withoutOverlapping(720)->onOneServer()->when($servesSites);

// Catches merged pull requests whose GitHub webhook never arrived, so their test sites still go.
Schedule::command('lifna:cleanup-merged-previews')->hourlyAt(20)->withoutOverlapping(120)->onOneServer()->when($servesSites);

// Previews stop after the site's time limit (1 hour unless the customer chose longer).
Schedule::command('lifna:stop-expired-previews')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()
    ->when(static fn (): bool => LocalDocker::enabled() || (bool) config('lifna.pod.enabled'));

// Hourly usage collection — keeps the storage panel fresh enough that the
// "Measured X ago" label is at most ~1 hour stale on its own.
// withoutOverlapping prevents pile-up if a previous run is still measuring
// (real-driver mode measures inside every env's container, so a slow host could spill).
// Without local Docker it still measures sites on Pods.
Schedule::command('lifna:collect-usage')->hourly()->withoutOverlapping(120)
    ->when(static fn (): bool => LocalDocker::enabled() || (bool) config('lifna.pod.enabled'));

// Monthly payout calculation — 1st of each month at 6 AM
Schedule::command('lifna:process-payouts')->monthlyOn(1, '06:00')->withoutOverlapping();

// Dedicated servers are billed in arrears for the month just ended. Reruns skip invoices already sent.
Schedule::command('lifna:invoice-servers')->monthlyOn(1, '07:00')->withoutOverlapping()->onOneServer();

// Process pending deletions daily at 4 AM
Schedule::command('lifna:process-deletions')->dailyAt('04:00')->withoutOverlapping(720);
// Deletions held up by a server that was offline or didn't answer
Schedule::command('lifna:process-deletions --waiting')->hourlyAt(25)->withoutOverlapping(120)->onOneServer();

// Drop tenant error events and issues past LIFNA_ERROR_TRACKING_RETENTION_DAYS.
Schedule::command('model:prune', ['--model' => [App\Models\ErrorEvent::class, App\Models\ErrorIssue::class, App\Models\PerformanceHour::class, App\Models\PerformanceRoute::class, App\Models\ServerUsageSample::class, App\Models\ServiceUsageHour::class, App\Models\UptimeIncident::class, App\Models\UptimeMonitorGap::class]])->dailyAt('04:30')->withoutOverlapping(720)->onOneServer();

// Purge expired data export files after their short download window
Schedule::command('lifna:expire-exports')->hourly()->withoutOverlapping(120);

// Closes DDEV transfers whose worker died, putting the site back if one was half-way in, and deletes old copies
Schedule::command('lifna:sweep-data-transfers')->everyMinute()->withoutOverlapping(30)->onOneServer();

// Auto-clean actions left running by killed workers (every minute). Keep the
// window longer than queue job timeouts so legitimate long deploy/sync steps
// are not marked failed just because a child process is quiet. Every minute, because a deploy
// waiting on a Pod has a heartbeat and is closed soon after that stops.
Schedule::command('lifna:sweep-stale-actions --minutes=35')->everyMinute()->withoutOverlapping(30);

// Refresh tenant health so installed sites stop showing stale installer state.
Schedule::command('lifna:check-environment-health')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()->when(static fn (): bool => LocalDocker::enabled() || (bool) config('lifna.pod.enabled'));

// UptimeRobot alerts if these pings stop, which means the scheduler or every queue worker is down.
Schedule::command('lifna:send-heartbeats')->everyMinute()->onOneServer();

// Checks every live site and emails its owner when it goes down and when it's back.
Schedule::command('lifna:check-uptime')->everyMinute()->withoutOverlapping(5)->onOneServer()
    ->when(static fn (): bool => config()->boolean('lifna.uptime.enabled'));

// Icons for the sites list, soon after a site goes live, is deployed or changes address, and otherwise once a day.
Schedule::command('lifna:refresh-favicons')->everyTenMinutes()->withoutOverlapping(30)->onOneServer()->when($servesSites);

// Customers' own scheduled jobs (Workers page); each run is queued so a slow one never delays the rest
Schedule::command('lifna:run-environment-schedules')->everyMinute()->withoutOverlapping(30);

// Run Drupal cron on every production environment every 15 minutes
Schedule::command('lifna:run-drupal-cron')->everyFifteenMinutes()->withoutOverlapping(30)->onOneServer()->when($servesSites);

// Put sites back on standard billing when an admin's free plan or discount reaches its end date
Schedule::command('lifna:expire-billing-deals')->hourlyAt(5)->withoutOverlapping(120)->onOneServer();

// Email site owners whose trial ends in 7 days, then again 1 day before
Schedule::command('lifna:notify-trial-ending')->dailyAt('08:00')->withoutOverlapping(720);
Schedule::command('lifna:notify-expiring-ai-connections')->dailyAt('08:15')->withoutOverlapping(60);

// Re-check DNS on sites with pending custom domains every 30 minutes
Schedule::command('lifna:verify-domains')->everyThirtyMinutes()->withoutOverlapping(60);

// Pick up email sending domains whose DNS Resend has verified since the last check.
Schedule::command('lifna:check-sending-domains')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();

// Catch live-domain redirect loops or broken CDN/origin state after domain sync.
Schedule::command('lifna:smoke-check-domains')->everyThirtyMinutes()->withoutOverlapping(60);

// Regenerate tenant routes and warm HTTPS hosts so Traefik issues/renews certs
Schedule::command('lifna:ensure-certificates --dispatch')->everyThirtyMinutes()->withoutOverlapping(60)->when($usesLocalDocker);

// Clean up stale Docker tenants and remove dead routes
Schedule::command('lifna:cleanup-tenants')->hourly()->withoutOverlapping(120)->when($usesLocalDocker);

// Advance failed-payment grace ladder daily at 1 AM
Schedule::command('lifna:enforce-billing-states')->dailyAt('01:00')->withoutOverlapping(720);

// Compare workspace plans with Stripe, in case an event was missed, and send trial and payment reminders
Schedule::command('lifna:workspace-billing')->dailyAt('08:15')->withoutOverlapping(720)->onOneServer();

// Expire release artifacts beyond the rollback policy; live and in-flight releases are kept
Schedule::command('lifna:prune-releases')->dailyAt('04:30')->withoutOverlapping(720)->onOneServer();

// Pod heartbeats arrive every 30 seconds; flag Pods that stop reporting. No-op until a Pod enrols.
Schedule::command('lifna:mark-stale-pods')->everyMinute()->withoutOverlapping(30)->onOneServer();
Schedule::command('lifna:sweep-pod-jobs')->everyMinute()->withoutOverlapping(30)->onOneServer();
Schedule::command('lifna:check-pod-alerts')->everyMinute()->withoutOverlapping(30)->onOneServer()
    ->when(static fn (): bool => (bool) config('lifna.pod.enabled'));
// Push notifications for new incidents. Everyone's count is worked out afresh, so a missed run loses nothing.
Schedule::command('lifna:notify-incidents')->everyMinute()->withoutOverlapping(30)->onOneServer()
    ->when(static fn (): bool => App\Services\Notifications\WebPushSender::configured());
// Moves Pods to LIFNA_POD_AGENT_VERSION; each Pod restarts only its agent, so sites keep serving.
Schedule::command('lifna:upgrade-pod-agents')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()
    ->when(static fn (): bool => (bool) config('lifna.pod.enabled') && (bool) config('lifna.pod.auto_upgrade'));
// Each opted-in server is only looked at in its own resize window, so running hourly covers every window.
Schedule::command('lifna:autoscale-servers')->hourlyAt(5)->withoutOverlapping(120)->onOneServer();
// Busy spells customers planned: up to a bigger size at one time, back down at another.
Schedule::command('lifna:run-server-size-schedules')->everyMinute()->withoutOverlapping(30)->onOneServer();
// Live sites share a Pod's spare memory, so their caps follow its size and how many environments it runs.
Schedule::command('lifna:sync-environment-memory')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()
    ->when(static fn (): bool => (bool) config('lifna.pod.enabled'));

// Recover from crashed build workers and remove leftover build workspaces
Schedule::command('lifna:reap-release-builds')->everyTenMinutes()->withoutOverlapping(30)->onOneServer()->when($usesLocalDocker);

// Move environments onto a newly published runner overnight, test environments first (or the
// configured canary first), stopping at the first site that fails to come back.
$runnerRollout = static fn (): array => array_values(array_filter([
    '--recreate',
    '--stop-on-failure',
    filled($canary = config()->string('lifna.docker.runner_rollout_canary', '')) ? "--canary={$canary}" : null,
]));
Schedule::command('lifna:refresh-runner-containers', $runnerRollout())
    ->dailyAt(config()->string('lifna.docker.runner_rollout_at', '03:30'))->withoutOverlapping()->onOneServer()->runInBackground()
    ->when(static fn (): bool => config()->boolean('lifna.docker.runner_auto_rollout'));
// The same rollout straight away, for a critical fix, once an admin presses Roll out now.
Schedule::command('lifna:refresh-runner-containers', $runnerRollout())
    ->everyMinute()->name('runner-rollout-now')->withoutOverlapping()->onOneServer()->runInBackground()
    ->when(static fn (): bool => app(App\Services\RunnerRolloutService::class)->isRequested() && ! app(App\Services\RunnerRolloutService::class)->isRunning())
    ->before(static fn () => app(App\Services\RunnerRolloutService::class)->takeRequest());

// Keeps the release number in the account menu and the list on What's new current, so no visitor waits for GitHub.
Schedule::call(static function (App\Services\Feedback\FeedbackRepository $repository): void {
    $repository->releases();
    $repository->features();
})->name('refresh-feedback-repository')->everyTenMinutes()->withoutOverlapping(10)->onOneServer();
