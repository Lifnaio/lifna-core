<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Services\EnvironmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One environment's regular health check. Unique, so checks behind a slow Pod are skipped rather than stacked up. */
class CheckEnvironmentHealthJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Longer than both Pod jobs a check waits for (120 + 360 seconds).
    public int $timeout = 600;

    // Outlasts a backup window ahead of it in the queue. A finished or failed job lets go sooner.
    public int $uniqueFor = 7200;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Environment $environment) {}

    public function uniqueId(): string
    {
        return (string) $this->environment->id;
    }

    public function handle(EnvironmentService $environments): void
    {
        $env = $this->environment->fresh();
        if (! $env instanceof Environment || $env->status !== 'active') {
            return;
        }

        try {
            $environments->performHealthCheck($env);
        } catch (Throwable $e) {
            // An unreachable Pod says nothing about the site, so its last known health stays.
            Log::warning('Environment health could not be checked.', ['environment' => $env->id, 'error' => $e->getMessage()]);
        }
    }
}
