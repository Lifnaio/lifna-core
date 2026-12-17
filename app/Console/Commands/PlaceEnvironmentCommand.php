<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\ExecutionTargetResolver;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class PlaceEnvironmentCommand extends Command
{
    protected $signature = 'lifna:env-place {site : Site slug} {env : Environment slug} {server : Server slug, e.g. a Pod or "local"}
        {--fresh : Remove the environment where it runs now and start it empty on the new server}
        {--force : Skip the confirmation for --fresh}';

    protected $description = 'Put an environment on a server (Pod or local) and create it there';

    public function handle(SiteProvisioningService $provisioner, ExecutionTargetResolver $resolver): int
    {
        $env = Environment::whereHas('site', fn ($q) => $q->where('slug', $this->argument('site')))
            ->where('slug', $this->argument('env'))
            ->first();
        $server = Server::where('slug', $this->argument('server'))->first();
        $site = $env?->site;
        if (! $env instanceof Environment || ! $site instanceof Site || ! $server instanceof Server) {
            $this->error('Unknown site, environment or server.');

            return self::FAILURE;
        }
        if ($server->isRevoked()) {
            $this->error("{$server->slug} is revoked.");

            return self::FAILURE;
        }
        if (! $server->acceptsSite($site)) {
            $this->error("{$server->slug} is dedicated to another customer.");

            return self::FAILURE;
        }
        if ($resolver->serverFor($env)->id === $server->id) {
            $this->info("{$site->slug}/{$env->slug} already runs on {$server->slug}.");

            return self::SUCCESS;
        }

        if (filled($env->server_path)) {
            if (! $this->option('fresh')) {
                $this->error("This environment already has a container and data. To move it to another Pod with its database and files, run lifna:env-move {$site->slug} {$env->slug} {$server->slug}; use --fresh only to start it empty on the new server.");

                return self::FAILURE;
            }
            if (! $this->option('force') && ! $this->confirm("Delete {$site->slug}/{$env->slug} and its files and database where it runs now, then start it empty on {$server->slug}?")) {
                return self::FAILURE;
            }
            try {
                $resolver->for($env)->deleteEnvironment($env);
            } catch (ServerExecutionUnavailableException $e) {
                $this->error('Could not remove it from its current server: ' . $e->getMessage());

                return self::FAILURE;
            }
        }

        $env->update(['server_id' => $server->isLocal() ? null : $server->id, 'status' => 'provisioning', 'health_message' => null]);
        $env->refresh();
        $this->info("Creating {$site->slug}/{$env->slug} on {$server->slug}...");
        try {
            $ok = $provisioner->createEnvironment($site, $env);
        } catch (ServerExecutionUnavailableException $e) {
            $env->update(['status' => 'failed', 'health_message' => $e->getMessage()]);
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $ok) {
            $this->error('Create failed: ' . $env->fresh()?->health_message);

            return self::FAILURE;
        }
        $env->update(['status' => 'active']);
        $this->info("Running on {$server->slug}.");

        return self::SUCCESS;
    }
}
