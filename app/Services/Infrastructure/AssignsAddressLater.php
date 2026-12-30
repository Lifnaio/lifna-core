<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;

/** A provider whose new servers have no address until they boot. */
interface AssignsAddressLater
{
    /**
     * @return array{ipv4: ?string, ipv6: ?string}
     *
     * @throws ServerProviderException
     */
    public function addresses(Server $server): array;
}
