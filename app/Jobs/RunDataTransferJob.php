<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DataTransfer;
use App\Services\DataTransferService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Runs one stage. A push is a chain of them, so no single job outlives the queue's retry_after. */
class RunDataTransferJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1700;

    public function __construct(public readonly DataTransfer $transfer, public readonly string $stage) {}

    public function handle(DataTransferService $transfers): void
    {
        $transfers->run($this->transfer, $this->stage);
    }

    // A timeout kills the worker before the service can clean up.
    public function failed(?\Throwable $exception): void
    {
        $transfer = $this->transfer->fresh();
        if ($transfer instanceof DataTransfer) {
            app(DataTransferService::class)->recover($transfer);
        }
    }
}
