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
            // Pod-hosted environments have no server_path; their Pod runs the check.
            ->where(fn ($q) => $q->whereNotNull('server_path')->orWhereHas('server', fn ($server) => $server->where('provider', '!=', 'local')));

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

            // An unreachable Pod says nothing about the site, and must not stop the sites after it being checked.
            try {
                $health = $provisioner->runHealthCheck($env);
            } catch (\Throwable $e) {
                $this->warn("{$site->slug}/{$env->slug}: could not be checked: {$e->getMessage()}");

                continue;
            }
            $env->recordHealth($health);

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
