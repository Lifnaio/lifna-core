<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RemoveMergedPreviewsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public int $backoff = 60;

    public function __construct(public readonly int $siteId) {}

    public function handle(PreviewEnvironmentCleanupService $cleanup): void
    {
        $site = Site::find($this->siteId);
        if (! $site instanceof Site) {
            return;
        }

        if (! $site->preview_cleanup_on_close) {
            return;
        }

        foreach ($cleanup->removablePreviews($site) as $env) {
            $closed = $cleanup->findClosedPullRequest($site, $env);
            // Only merges: a pull request closed without merging is handled by its own webhook and the nightly sweep.
            if ($closed !== null && $closed['merged']) {
                DeletePreviewEnvironmentJob::dispatch($env->id, $closed['number'])->onQueue('provisioning');
            }
        }
    }
}
