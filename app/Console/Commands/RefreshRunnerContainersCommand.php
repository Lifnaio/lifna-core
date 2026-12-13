<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;
use Throwable;

class RefreshRunnerContainersCommand extends Command
{
    protected $signature = 'lifna:refresh-runner-containers
        {--site= : Only this site slug}
        {--recreate : Recreate containers still on an older runner image (restarts each site briefly)}';

    protected $description = 'List or recreate active tenant containers that run an older Drupal runner image';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $query = Environment::with('site')
            ->where('status', 'active')
            ->whereHas('site', fn ($site) => $site->where('status', 'active'));

        if ($slug = $this->option('site')) {
            $query->whereHas('site', fn ($site) => $site->where('slug', $slug));
        }

        $envs = $query->orderBy('id')->get();
        $recreate = (bool) $this->option('recreate');
        $stale = 0;
        $recreated = 0;
        $failed = 0;

        // One environment at a time, so only one tenant is restarting at any moment.
        foreach ($envs as $env) {
            $label = ($env->site->slug ?? "site {$env->site_id}") . "/{$env->slug}";
            try {
                $result = $provisioner->refreshRunnerContainer($env, $recreate);
            } catch (Throwable $e) {
                $result = ['success' => false, 'stale' => false, 'recreated' => false, 'output' => $e->getMessage()];
            }

            if (! $result['success']) {
                $failed++;
                $this->error("{$label}: {$result['output']}");
            } elseif ($result['recreated']) {
                $recreated++;
                $this->info("{$label}: recreated.");
            } elseif ($result['skipped'] ?? false) {
                $this->line("{$label}: skipped. {$result['output']}");
            } elseif ($result['stale']) {
                $stale++;
                $this->warn("{$label}: on an older runner image.");
            } else {
                $this->line("{$label}: current.");
            }
        }

        $this->newLine();
        $this->info("Checked {$envs->count()} environment(s). Recreated: {$recreated}. Still on an older image: {$stale}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
