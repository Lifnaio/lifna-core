<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Server;
use App\Models\Site;
use App\Services\Demo\DemoMode;
use Carbon\CarbonInterface;

/**
 * The Drupal cron Lifna runs itself (lifna:run-drupal-cron), described for the jobs list so it
 * never claims a site has no scheduled jobs while cron is in fact running.
 */
class LifnaManagedCron
{
    public const string COMMAND = 'drush cron';

    public const string SCHEDULE = '*/15 * * * *';

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
        private readonly OperationHeartbeat $heartbeat,
    ) {}

    /** Why Lifna won't run cron on a production environment right now, or null when it will. */
    public function skipReason(Environment $env): ?string
    {
        if ($this->waiting($env)) {
            return 'it is not active.';
        }
        if ($this->replacedByOwnJob($env)) {
            return 'it runs Drupal cron on its own schedule.';
        }
        try {
            if ($this->provisioner->browserInstallPending($env)) {
                return 'Drupal installer is pending.';
            }
        } catch (ServerExecutionUnavailableException $e) {
            return $e->getMessage();
        }

        // A Pod can't say its installer is pending, and drush has no cron command until Drupal is installed.
        return $env->hasGoneLive() ? null : 'Drupal is not installed yet.';
    }

    public function run(Environment $env): void
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return;
        }
        $action = $this->recorder->start('cron', $site, $env, null, "Scheduled Drupal cron on {$env->name}");
        try {
            $result = $this->heartbeat->during($action, fn (): array => $this->provisioner->runDrushCommand($env, 'cron'));
        } catch (ServerExecutionUnavailableException $e) {
            $action->fail("Cron could not run: {$e->getMessage()}");

            return;
        }
        $output = trim((string) $result['output']);
        $action->update(['log' => ($action->log ?? '') . $output . "\n"]);

        if ($result['success']) {
            $action->succeed("Cron ran for {$site->slug}/{$env->slug}.");
        } else {
            $action->fail('drush cron failed: ' . $output);
        }
    }

    /** Whether Lifna's own cron covers this environment, by the same rules the command applies. */
    public function covers(Environment $env): bool
    {
        return $this->runsFor($env) && ! $this->replacedByOwnJob($env);
    }

    /** Whether Lifna would run cron here if the environment had no cron job of its own. */
    public function runsFor(Environment $env): bool
    {
        return $env->isProduction() && $this->reachesServerOf($env);
    }

    /** The command skips anything that isn't live, such as a paused site or one whose last deploy failed. */
    public function waiting(Environment $env): bool
    {
        $site = $env->site;

        return $env->status !== 'active' || ! $site instanceof Site || $site->status !== 'active';
    }

    private function reachesServerOf(Environment $env): bool
    {
        // Demo installs simulate background work rather than run it, so they show cron as Lifna would run it.
        if (DemoMode::enabled()) {
            return true;
        }
        $server = $env->server;
        if (! $server instanceof Server || $server->isLocal()) {
            return LocalDocker::enabled();
        }

        return ! $server->isRevoked() && config()->boolean('lifna.pod.enabled');
    }

    /** Lifna steps back when the environment has its own enabled job that runs drush cron. */
    public function replacedByOwnJob(Environment $env): bool
    {
        return $env->workers()->where('type', 'schedule')->where('enabled', true)->get()
            ->contains(fn (EnvironmentWorker $worker): bool => $worker->runsDrupalCron());
    }

    public function nextRunAt(): CarbonInterface
    {
        $now = now();

        return $now->copy()->startOfHour()->addMinutes((intdiv($now->minute, 15) + 1) * 15);
    }

    /** Leaves out a run Lifna lost track of, whose result nobody knows. */
    public function lastRun(Environment $env): ?Action
    {
        return Action::query()->where('environment_id', $env->id)->where('type', 'cron')->whereNull('user_id')->where('status', '!=', 'cancelled')->latest('id')->first();
    }
}
