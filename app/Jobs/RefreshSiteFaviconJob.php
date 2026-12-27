<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Site;
use App\Services\SiteFaviconService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RefreshSiteFaviconJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $siteId) {}

    public function uniqueId(): string
    {
        return (string) $this->siteId;
    }

    public function handle(SiteFaviconService $favicons): void
    {
        $site = Site::query()->find($this->siteId);
        if ($site instanceof Site) {
            $favicons->refresh($site);
        }
    }
}
