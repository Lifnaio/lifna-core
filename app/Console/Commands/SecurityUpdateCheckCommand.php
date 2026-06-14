<?php

namespace App\Console\Commands;

use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Site;
use Illuminate\Console\Command;

class SecurityUpdateCheckCommand extends Command
{
    protected $signature = 'lifna:security-updates {--site=}';

    protected $description = 'Check for Drupal security updates on eligible sites';

    public function handle(): int
    {
        $query = Site::where('status', 'active')
            ->where('auto_security_updates', true)
            ->whereIn('billing_status', ['active', 'exempt']);

        if ($siteSlug = $this->option('site')) {
            $query->where('slug', $siteSlug);
        }

        $sites = $query->get();
        $count = 0;

        foreach ($sites as $site) {
            // Don't run if there's already a pending/active run
            $pending = $site->securityUpdateRuns()
                ->whereIn('status', ['pending', 'checking', 'building', 'deploying', 'awaiting_approval'])
                ->exists();

            if ($pending) {
                $this->line("Skipping {$site->slug} — update already in progress.");

                continue;
            }

            SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
            $count++;
            $this->line("Queued security update check for: {$site->slug}");
        }

        $this->info("Queued {$count} security update check(s).");

        return self::SUCCESS;
    }
}
