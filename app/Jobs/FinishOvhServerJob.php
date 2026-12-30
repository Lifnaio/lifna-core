<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Server;
use App\Services\Infrastructure\OvhCloudProvider;
use App\Services\Infrastructure\PodHostService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/** OVHcloud gives a server its address, and lets its backups be scheduled, only once it is built. */
class FinishOvhServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $maxExceptions = 5;

    public int $backoff = 60;

    public int $timeout = 120;

    public function __construct(private readonly Server $server, private readonly bool $backups) {}

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    public function handle(OvhCloudProvider $ovh, PodHostService $hosts): void
    {
        $server = $this->server->fresh();
        if ($server === null || $server->isRevoked() || $server->provider_server_id === null) {
            return;
        }
        if (! $ovh->isBuilt($server)) {
            $this->release(60);

            return;
        }
        $hosts->refreshAddresses($server);
        if ($this->backups) {
            $ovh->turnOnBackups($server);
        }
    }

    public function failed(?\Throwable $e): void
    {
        Log::error('An OVHcloud server was not fully set up, so it may have no daily backups', ['server' => $this->server->slug, 'error' => $e?->getMessage()]);
    }
}
