<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\EnvironmentWorker;
use App\Services\EnvironmentWorkerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunScheduledWorkerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 960;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly EnvironmentWorker $worker,
        public readonly string $trigger = 'schedule',
        public readonly ?int $userId = null,
    ) {}

    public function handle(EnvironmentWorkerService $workers): void
    {
        $workers->runSchedule($this->worker, $this->trigger, $this->userId);
    }
}
