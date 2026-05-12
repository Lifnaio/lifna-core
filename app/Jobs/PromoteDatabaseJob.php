<?php

namespace App\Jobs;

use App\Models\Action;
use App\Models\Site;
use App\Services\DatabasePromotionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PromoteDatabaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Long-running, partially side-effecting (creates volumes, mutates settings).
    // Don't auto-retry — failures auto-revert; retrying without operator review
    // would either re-do work or stomp the revert.
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        private readonly Site $site,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(DatabasePromotionService $service): void
    {
        $action = $this->actionId ? Action::find($this->actionId) : null;
        $action?->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);

        try {
            $action?->progress(10, 'Backing up envs and bringing up MariaDB sidecar...');
            $result = $service->promoteToMariadb($this->site);
            $action?->update(['log' => ($action->log ?? '') . $result['output']]);

            if ($result['success']) {
                $action?->succeed("Site {$this->site->slug} promoted to MariaDB.");
            } else {
                $action?->fail('Promotion failed and was rolled back to SQLite.');
            }
        } catch (\Throwable $e) {
            Log::error('PromoteDatabaseJob threw', ['site' => $this->site->slug, 'error' => $e->getMessage()]);
            $action?->fail('Promotion error: ' . $e->getMessage());
        }
    }
}
