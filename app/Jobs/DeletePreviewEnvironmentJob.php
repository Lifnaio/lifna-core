<?php

namespace App\Jobs;

use App\Models\Environment;
use App\Services\GitHubService;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DeletePreviewEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A deploy or provision in flight can take a while; keep waiting for it to finish.
    public int $tries = 30;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    public function __construct(public readonly int $environmentId, public readonly int $pullRequestNumber, public readonly bool $merged = true) {}

    public function handle(PreviewEnvironmentCleanupService $cleanup, GitHubService $github): void
    {
        $env = Environment::find($this->environmentId);
        if (! $env instanceof Environment) {
            return;
        }

        // Another pull request on the same branch may still be using this preview; GitHub is asked again
        // right before removing it, and an unanswered question means wait, never delete.
        $inReview = $cleanup->branchStillInReview($env, $github);
        if ($inReview === true) {
            Log::info('Preview kept: another pull request for its branch is open', ['environment' => $env->id, 'closed_pull_request' => $this->pullRequestNumber]);

            return;
        }
        if ($inReview === null) {
            $this->release(300);

            return;
        }

        if (! $cleanup->remove($env, $this->pullRequestNumber, $this->merged)) {
            $this->release(120);
        }
    }
}
