<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;

/**
 * Creates and destroys Pod hosts at an infrastructure provider. Only the host's lifecycle lives
 * here; everything that runs on the host is the Pod agent's job.
 */
interface ServerProvider
{
    /** @param array{server_type?: string, location?: string} $options */
    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer;

    public function destroyServer(Server $server): void;
}
