<?php

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Services\SyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SyncEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        private readonly Environment $source,
        private readonly Environment $target,
        private readonly int $userId,
        private readonly string $mode = 'full',
    ) {}

    public function handle(SyncService $syncService): void
    {
        try {
            $syncService->runSync($this->source->fresh(), $this->target->fresh(), \App\Models\User::find($this->userId), $this->mode);
        } catch (\Throwable $e) {
            Log::error('Sync job failed', [
                'source' => $this->source->slug,
                'target' => $this->target->slug,
                'error' => $e->getMessage(),
            ]);
            $this->target->update([
                'status' => 'active',
                'health_message' => substr('Sync failed: ' . $e->getMessage(), 0, 60000),
            ]);
        }
    }

    // A timeout kills the worker before handle() can clean up.
    public function failed(?\Throwable $exception): void
    {
        $msg = 'Sync stopped: ' . ($exception?->getMessage() ?? 'the worker ended before it finished.');
        Action::where('environment_id', $this->target->id)
            ->where('type', 'sync')
            ->whereIn('status', ['pending', 'running'])
            ->get()
            ->each(fn (Action $action) => $action->fail($msg));
        $this->target->update(['status' => 'active', 'health_message' => substr($msg, 0, 60000)]);
    }
}
