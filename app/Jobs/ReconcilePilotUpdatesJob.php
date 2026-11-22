<?php

namespace App\Jobs;

use App\Models\Site;
use App\Services\PilotReconciliationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReconcilePilotUpdatesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 10;

    public int $timeout = 300;

    public int $backoff = 240;

    public function __construct(public readonly int $siteId) {}

    public function handle(PilotReconciliationService $reconciliation): void
    {
        $site = Site::find($this->siteId);
        if ($site && $site->git_provider === 'github') {
            $reconciliation->reconcile($site);
        }
    }
}
