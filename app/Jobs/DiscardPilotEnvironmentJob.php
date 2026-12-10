<?php

namespace App\Jobs;

use App\Models\PilotTask;
use App\Services\PilotEnvironmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DiscardPilotEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A preparation job can hold the run for up to ~30 minutes; keep waiting for it to let go.
    public int $tries = 40;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    public function __construct(public readonly int $taskId, public readonly string $message) {}

    public function handle(PilotEnvironmentService $environments): void
    {
        $task = PilotTask::find($this->taskId);
        if (! $task instanceof PilotTask || $task->environment_id === null) {
            return;
        }
        if (! $environments->discard($task, $this->message)) {
            $this->release(60);
        }
    }
}
