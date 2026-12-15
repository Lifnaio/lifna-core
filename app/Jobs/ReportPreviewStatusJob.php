<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Models\Site;
use App\Services\PreviewStatusReporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Reads the environment when it runs rather than when it was queued, so a
 * burst of status changes collapses into one GitHub update with the latest state.
 */
class ReportPreviewStatusJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $uniqueFor = 600;

    public function __construct(public readonly int $environmentId) {}

    public static function dispatchFor(Environment $env): void
    {
        if (! config('lifna.github.preview_status') || ! $env->isPreview()) {
            return;
        }

        $site = Site::withTrashed()->find($env->site_id);
        if (! $site instanceof Site || $site->git_provider !== 'github' || blank($site->git_remote_url)) {
            return;
        }

        static::dispatch($env->id)->onQueue('default')->afterCommit();
    }

    public function uniqueId(): string
    {
        return (string) $this->environmentId;
    }

    public function handle(PreviewStatusReporter $reporter): void
    {
        $env = Environment::withTrashed()->find($this->environmentId);
        if ($env instanceof Environment) {
            $reporter->report($env);
        }
    }
}
