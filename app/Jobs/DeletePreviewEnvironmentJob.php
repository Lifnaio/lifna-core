<?php

namespace App\Jobs;

use App\Models\Environment;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DeletePreviewEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A deploy or provision in flight can take a while; keep waiting for it to finish.
    public int $tries = 30;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    public function __construct(public readonly int $environmentId, public readonly int $pullRequestNumber, public readonly bool $merged = true) {}

    public function handle(PreviewEnvironmentCleanupService $cleanup): void
    {
        $env = Environment::find($this->environmentId);
        if (! $env instanceof Environment) {
            return;
        }

        if (! $cleanup->remove($env, $this->pullRequestNumber, $this->merged)) {
            $this->release(120);
        }
    }
}
