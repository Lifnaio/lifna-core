<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Services\EnvironmentWorkerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncEnvironmentWorkersJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly Environment $environment) {}

    public function uniqueId(): string
    {
        return (string) $this->environment->id;
    }

    public function handle(EnvironmentWorkerService $workers): void
    {
        $env = $this->environment->fresh();
        // Paused, failed or still-provisioning environments sync when they next start.
        if (! $env instanceof Environment || $env->status !== 'active') {
            return;
        }

        $result = $workers->sync($env);
        if (! $result['success']) {
            Log::warning('Could not sync environment workers', ['environment' => $env->id, 'output' => $result['output']]);
        }
    }
}
