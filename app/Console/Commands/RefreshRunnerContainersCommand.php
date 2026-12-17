<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;
use Throwable;

class RefreshRunnerContainersCommand extends Command
{
    protected $signature = 'lifna:refresh-runner-containers
        {--site= : Only this site slug}
        {--recreate : Recreate containers still on an older runner image (restarts each site briefly)}
        {--canary= : Recreate this site/env first and stop unless it comes back healthy}
        {--stop-on-failure : Stop at the first environment that fails to recreate or comes back unhealthy}';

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
        $stopOnFailure = (bool) $this->option('stop-on-failure');

        if (is_string($canary = $this->option('canary')) && $canary !== '') {
            if (! $recreate) {
                $this->error('--canary only makes sense with --recreate.');

                return self::FAILURE;
            }

            [$siteSlug, $envSlug] = array_pad(explode('/', $canary, 2), 2, 'main');
            $canaryEnv = $envs->first(fn (Environment $env): bool => $env->site instanceof Site && $env->site->slug === $siteSlug && $env->slug === $envSlug);
            if (! $canaryEnv instanceof Environment) {
                $this->error("Canary {$siteSlug}/{$envSlug} is not an active environment.");

                return self::FAILURE;
            }

            [$ok] = $this->refresh($provisioner, $canaryEnv, true);
            if (! $ok) {
                $this->error('Canary failed; no other environment was touched.');

                return self::FAILURE;
            }

            $envs = $envs->reject(fn (Environment $env): bool => $env->is($canaryEnv))->values();
        }

        $stale = 0;
        $recreated = 0;
        $failed = 0;

        // One environment at a time, so only one tenant is restarting at any moment.
        foreach ($envs as $env) {
            [$ok, $state] = $this->refresh($provisioner, $env, $recreate);
            match ($state) {
                'recreated' => $recreated++,
                'stale' => $stale++,
                default => null,
            };

            if (! $ok) {
                $failed++;
                if ($stopOnFailure) {
                    $this->error('Stopping at the first failure.');

                    break;
                }
            }
        }

        $this->newLine();
        $this->info("Checked {$envs->count()} environment(s). Recreated: {$recreated}. Still on an older image: {$stale}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return array{0: bool, 1: string} */
    private function refresh(SiteProvisioningService $provisioner, Environment $env, bool $recreate): array
    {
        $label = ($env->site->slug ?? "site {$env->site_id}") . "/{$env->slug}";
        try {
            $result = $provisioner->refreshRunnerContainer($env, $recreate);
        } catch (Throwable $e) {
            $result = ['success' => false, 'stale' => false, 'recreated' => false, 'output' => $e->getMessage()];
        }

        if (! $result['success']) {
            $this->error("{$label}: {$result['output']}");

            return [false, 'failed'];
        }

        if ($result['recreated']) {
            // A container can start on the new image and still not serve, so a recreate only counts once the site answers.
            try {
                $health = $provisioner->runHealthCheck($env->fresh() ?? $env);
            } catch (Throwable $e) {
                $health = ['success' => false, 'message' => $e->getMessage()];
            }

            if (! $health['success']) {
                $this->error("{$label}: recreated but unhealthy. {$health['message']}");

                return [false, 'recreated'];
            }

            $this->info("{$label}: recreated.");

            return [true, 'recreated'];
        }

        if ($result['skipped'] ?? false) {
            $this->line("{$label}: skipped. {$result['output']}");

            return [true, 'skipped'];
        }

        if ($result['stale']) {
            $this->warn("{$label}: on an older runner image.");

            return [true, 'stale'];
        }

        $this->line("{$label}: current.");

        return [true, 'current'];
    }
}
