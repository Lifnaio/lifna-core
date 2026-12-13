<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ReleaseArtifactException;
use App\Models\Release;
use App\Services\ReleaseBuilder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class BuildReleaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A retry would rerun untrusted build scripts; a failed build is reported, not repeated.
    public int $tries = 1;

    public int $timeout;

    public function __construct(
        public readonly int $releaseId,
        public readonly string $environmentType = 'production',
    ) {
        $this->timeout = config()->integer('lifna.releases.build.timeout_seconds', 1200) + 300;
        $this->onQueue('builds');
    }

    public function handle(ReleaseBuilder $builder): void
    {
        $release = Release::query()->with('site')->find($this->releaseId);
        if (! $release instanceof Release || $release->status !== 'building' || $release->site === null) {
            return;
        }

        try {
            $builder->build($release->site, $release->source_commit, $release->source_ref, $this->environmentType, $release);
        } catch (ReleaseArtifactException) {
            // Already recorded on the release with a redacted reason.
        }
    }
}
