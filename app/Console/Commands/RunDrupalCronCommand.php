<?php

namespace App\Console\Commands;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\OperationHeartbeat;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

/**
 * Run `drush cron` on every active site's production environment.
 * Records an Action per site so the activity log captures system-triggered cron runs too.
 */
class RunDrupalCronCommand extends Command
{
    protected $signature = 'lifna:run-drupal-cron {--site= : Run only for this site slug}';

    protected $description = 'Run Drupal cron on production environments of active sites';

    public function handle(SiteProvisioningService $provisioner, ActionRecorder $recorder, OperationHeartbeat $heartbeat): int
    {
        $query = Site::where('status', 'active');
        if ($slug = $this->option('site')) {
            $query->where('slug', $slug);
        }

        $sites = $query->with('productionEnvironment')->get();
        $ran = 0;

        foreach ($sites as $site) {
            $env = $site->productionEnvironment;
            if (! $env instanceof Environment) {
                continue;
            }
            if ($env->status !== 'active') {
                continue;
            }
            if ($env->workers()->where('type', 'schedule')->where('enabled', true)->get()->contains(fn ($worker): bool => $worker->runsDrupalCron())) {
                $this->line("Skipping {$site->slug}/{$env->slug}: it runs Drupal cron on its own schedule.");

                continue;
            }
            try {
                $installPending = $provisioner->browserInstallPending($env);
            } catch (ServerExecutionUnavailableException $e) {
                $this->warn("Skipping {$site->slug}/{$env->slug}: {$e->getMessage()}");

                continue;
            }
            if ($installPending) {
                $this->line("Skipping {$site->slug}/{$env->slug}: Drupal installer is pending.");

                continue;
            }

            // A Pod can't say its installer is pending, and drush has no cron command until Drupal is installed.
            if (! $env->hasGoneLive()) {
                $this->line("Skipping {$site->slug}/{$env->slug}: Drupal is not installed yet.");

                continue;
            }

            $action = $recorder->start('cron', $site, $env, null, "Scheduled Drupal cron on {$env->name}");
            try {
                $result = $heartbeat->during($action, fn (): array => $provisioner->runDrushCommand($env, 'cron'));
            } catch (ServerExecutionUnavailableException $e) {
                // One unreachable environment (a Pod that is offline, or a local-Docker site on a Pod-only
                // install) must not stop cron for every site after it.
                $action->fail("Cron could not run: {$e->getMessage()}");
                $this->warn("Skipping {$site->slug}/{$env->slug}: {$e->getMessage()}");

                continue;
            }
            $action->update(['log' => ($action->log ?? '') . trim((string) $result['output']) . "\n"]);

            if ($result['success']) {
                $action->succeed("Cron ran for {$site->slug}/{$env->slug}.");
                $ran++;
            } else {
                $action->fail('drush cron failed: ' . trim((string) $result['output']));
            }
        }

        $this->info("Drupal cron ran on {$ran} site(s).");

        return self::SUCCESS;
    }
}
