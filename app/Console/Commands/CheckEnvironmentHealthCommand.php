<?php

namespace App\Console\Commands;

use App\Jobs\CheckEnvironmentHealthJob;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Console\Command;

class CheckEnvironmentHealthCommand extends Command
{
    protected $signature = 'lifna:check-environment-health {--site=} {--environment=}';

    protected $description = 'Refresh health status for active provisioned environments';

    public function handle(): int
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

        $queued = 0;
        foreach ($query->get() as $env) {
            if ($env->site instanceof Site) {
                // On a worker, because waiting here for every Pod in turn leaves a second scheduler running beside this one.
                CheckEnvironmentHealthJob::dispatch($env)->onQueue('usage');
                $queued++;
            }
        }

        $this->info("Queued health checks for {$queued} environment(s).");

        return self::SUCCESS;
    }
}
