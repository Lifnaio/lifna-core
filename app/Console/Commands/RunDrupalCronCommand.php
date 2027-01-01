<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunDrupalCronJob;
use App\Models\Environment;
use App\Models\Site;
use App\Services\LifnaManagedCron;
use Illuminate\Console\Command;

class RunDrupalCronCommand extends Command
{
    protected $signature = 'lifna:run-drupal-cron {--site= : Run only for this site slug}';

    protected $description = 'Queue Drupal cron on production environments of active sites';

    public function handle(LifnaManagedCron $cron): int
    {
        $query = Site::where('status', 'active');
        if ($slug = $this->option('site')) {
            $query->where('slug', $slug);
        }

        $queued = 0;
        foreach ($query->with('productionEnvironment')->get() as $site) {
            $env = $site->productionEnvironment;
            if (! $env instanceof Environment) {
                continue;
            }
            $reason = $cron->skipReason($env);
            if ($reason !== null) {
                $this->line("Skipping {$site->slug}/{$env->slug}: {$reason}");

                continue;
            }

            // On a worker, because waiting here for every Pod in turn leaves a second scheduler running beside this one.
            RunDrupalCronJob::dispatch($env)->onQueue('usage');
            $queued++;
        }

        $this->info("Queued Drupal cron for {$queued} site(s).");

        return self::SUCCESS;
    }
}
