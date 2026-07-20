<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Site;
use App\Services\UsageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CollectUsageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(private readonly Site $site) {}

    public function handle(UsageService $usageService): void
    {
        $usageService->collectUsage($this->site);
    }
}
