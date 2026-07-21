<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class RepairTenantRuntimeConfigCommand extends Command
{
    protected $signature = 'lifna:repair-tenant-runtime {--site= : Limit to one site slug} {--env= : Limit to one environment slug}';

    protected $description = 'Repair Lifna-managed Drupal runtime settings in active tenant containers';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $query = Environment::with('site')
            ->where('status', 'active')
            ->whereHas('site', fn ($site) => $site->where('status', 'active'));

        if ($site = $this->option('site')) {
            $query->whereHas('site', fn ($siteQuery) => $siteQuery->where('slug', $site));
        }

        if ($env = $this->option('env')) {
            $query->where('slug', $env);
        }

        $environments = $query->get();
        if ($environments->isEmpty()) {
            $this->info('No active tenant environments matched.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($environments as $environment) {
            if (! $environment->site instanceof Site) {
                $failed++;
                $this->error("Skipping environment {$environment->id}: missing site.");

                continue;
            }

            $this->line("Repairing {$environment->site->slug}/{$environment->slug}...");
            $result = $provisioner->repairRuntimeConfig($environment);

            if ($result['success'] ?? false) {
                $this->info('  repaired');

                continue;
            }

            $failed++;
            $this->error('  failed: ' . trim((string) ($result['output'] ?? 'unknown error')));
        }

        $this->info("Checked {$environments->count()} environment(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
