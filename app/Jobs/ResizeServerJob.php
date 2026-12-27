<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Server;
use App\Services\Infrastructure\ServerResizeService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ResizeServerJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A retry would power the server off a second time, so a failure is recorded instead.
    public int $tries = 1;

    // Shutdown, the provider's resize and power-on together can take a quarter of an hour on large disks.
    public int $timeout = 1800;

    public function __construct(private readonly Server $server, private readonly bool $automatic = false) {}

    public function handle(ServerResizeService $resizes): void
    {
        $resizes->perform($this->server->fresh() ?? $this->server, $this->automatic);
    }

    // Only reached when the worker is killed or times out; perform() records every other failure itself.
    public function failed(): void
    {
        app(ServerResizeService::class)->abandon($this->server->fresh() ?? $this->server);
    }
}
