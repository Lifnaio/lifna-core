<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

/** The inbound rules every provider's Pod firewall shares. */
final class PodFirewall
{
    public const string NAME = 'lifna-pods';

    /** @return list<array{protocol: string, port: ?string, sources: list<string>, description: string}> */
    public static function inbound(): array
    {
        $everywhere = ['0.0.0.0/0', '::/0'];
        $ssh = array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.pod.ssh_sources')))));

        return [
            ['protocol' => 'tcp', 'port' => '22', 'sources' => $ssh ?: $everywhere, 'description' => 'SSH'],
            ['protocol' => 'tcp', 'port' => '80', 'sources' => $everywhere, 'description' => 'HTTP'],
            ['protocol' => 'tcp', 'port' => '443', 'sources' => $everywhere, 'description' => 'HTTPS'],
            ['protocol' => 'icmp', 'port' => null, 'sources' => $everywhere, 'description' => 'Ping'],
        ];
    }
}
