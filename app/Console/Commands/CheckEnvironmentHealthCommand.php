<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class CheckEnvironmentHealthCommand extends Command
{
    protected $signature = 'lifna:check-environment-health {--site=} {--environment=}';

    protected $description = 'Refresh health status for active provisioned environments';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $query = Environment::query()
            ->with('site')
            ->where('status', 'active')
            ->whereNotNull('server_path');

        if ($siteSlug = $this->option('site')) {
            $query->whereHas('site', fn ($siteQuery) => $siteQuery->where('slug', $siteSlug));
        }

        if ($envSlug = $this->option('environment')) {
            $query->where('slug', $envSlug);
        }

        $checked = 0;
        foreach ($query->get() as $env) {
            $site = $env->site;
            if (! $site instanceof Site) {
                continue;
            }

            $health = $provisioner->runHealthCheck($env);
            $env->update([
                'health_ok' => $health['success'],
                'health_message' => $health['message'],
                'last_health_check_at' => now(),
            ]);

            $checked++;
            $this->line(sprintf(
                '%s/%s: %s',
                $site->slug,
                $env->slug,
                $health['message'],
            ));
        }

        $this->info("Checked {$checked} environment(s).");

        return self::SUCCESS;
    }
}
