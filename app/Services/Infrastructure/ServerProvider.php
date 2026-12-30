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
    /** @param array{server_type?: string, location?: string, backups?: bool} $options */
    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer;

    public function destroyServer(Server $server): void;

    /**
     * Moves the server to another size in place: shut down, change type, power on. Blocks until the
     * server is back on.
     *
     * @throws ServerProviderException
     */
    public function resizeServer(Server $server, string $serverType): void;

    /** Whether a bigger size brings a bigger disk. A disk never shrinks, so then the server can't come back down. */
    public function resizeGrowsDisk(): bool;

    /**
     * Whether the provider has this size free in the region right now; null when it doesn't say. Even a yes is no promise.
     *
     * @throws ServerProviderException
     */
    public function sizeAvailable(string $serverType, string $location): ?bool;

    public function configured(): bool;

    /**
     * Regions and machine sizes on offer, with monthly prices keyed by region in the provider's
     * currency (monthly_eur, monthly_usd or monthly_gbp), before VAT. monthly_backups is set
     * where backups aren't charged as a share of the price.
     *
     * @return array{locations: list<array{name: string, city: string, country: string}>, server_types: list<array{name: string, label?: string, family?: string, cores: int, memory_gb: float, disk_gb: int, architecture: string, monthly_eur?: array<string, string>, monthly_usd?: array<string, string>, monthly_gbp?: array<string, string>, monthly_backups?: array<string, float>}>}
     *
     * @throws ServerProviderException
     */
    public function catalogue(): array;
}
