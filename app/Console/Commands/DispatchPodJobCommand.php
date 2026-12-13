<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\PodJobService;
use Illuminate\Console\Command;

class DispatchPodJobCommand extends Command
{
    protected $signature = 'lifna:pod-job {slug : Server slug} {operation : e.g. pod.reconcile} {--params= : JSON object of parameters}';

    protected $description = 'Queue one signed operation for a Pod (for operators and testing)';

    public function handle(PodJobService $jobs): int
    {
        $server = Server::where('slug', $this->argument('slug'))->first();
        if (! $server instanceof Server) {
            $this->error('No server with that slug.');

            return self::FAILURE;
        }
        $params = json_decode((string) ($this->option('params') ?? '{}'), true);
        if (! is_array($params) || array_is_list($params) && $params !== []) {
            $this->error('--params must be a JSON object.');

            return self::FAILURE;
        }
        /** @var array<string, mixed> $params */
        try {
            $job = $jobs->dispatch($server, (string) $this->argument('operation'), $params);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Queued {$job->operation} as job {$job->job_id}.");

        return self::SUCCESS;
    }
}
