<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DeletionRequest;
use App\Services\DeletionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessDeletionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    // Each Pod teardown can wait several minutes for an offline Pod; match the worker's --timeout.
    public int $timeout = 1800;

    public function __construct(private readonly DeletionRequest $request) {}

    public function handle(DeletionService $deletionService): void
    {
        match ($this->request->type) {
            'account' => $deletionService->processAccountDeletion($this->request),
            'site' => $deletionService->processSiteDeletion($this->request),
            default => $deletionService->processSiteDeletion($this->request),
        };
    }
}
