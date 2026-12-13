<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

final readonly class ProvisionedServer
{
    public function __construct(
        public string $providerServerId,
        public string $location,
        public string $serverType,
        public ?string $ipv4,
        public ?string $ipv6,
    ) {}
}
