<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

/**
 * Recreate an environment's container in place — keeps the volume (data persists),
 * but re-runs the underlying `docker run` so a freshly-built image is used.
 * Useful after rebuilding lifna/drupal-runner.
 */
class RecreateEnvironmentCommand extends Command
{
    protected $signature = 'lifna:recreate-env {site : Site slug} {env=main : Environment slug}';

    protected $description = 'Recreate the container for an environment using the latest image (volume persists)';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $env = Environment::whereHas('site', fn ($q) => $q->where('slug', $this->argument('site')))
            ->where('slug', $this->argument('env'))
            ->first();

        if (! $env) {
            $this->error("No environment '{$this->argument('env')}' for site '{$this->argument('site')}'.");

            return self::FAILURE;
        }

        $this->info("Recreating container for {$env->site->slug}/{$env->slug}...");
        $ok = $provisioner->createEnvironment($env->site, $env);

        if ($ok) {
            $env->refresh();
            $env->update(['status' => 'active', 'health_message' => null]);

            if (! $env->site->environments()->where('status', 'failed')->exists()) {
                $env->site->update(['status' => 'active']);
            }
        }

        $this->{$ok ? 'info' : 'error'}($ok
            ? 'Container recreated. Volume preserved.'
            : 'Recreate failed — check the logs.');

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
