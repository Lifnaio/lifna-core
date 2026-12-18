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
            ->where('pilot_security_updates_enabled', true)
            ->whereIn('billing_status', ['active', 'exempt', 'server']);

        if ($siteSlug = $this->option('site')) {
            $query->where('slug', $siteSlug);
        }

        $sites = $query->get();
        $count = 0;

        foreach ($sites as $site) {
            SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
            $count++;
            $this->line("Queued security update check for: {$site->slug}");
        }

        $this->info("Queued {$count} security update check(s).");

        return self::SUCCESS;
    }
}
