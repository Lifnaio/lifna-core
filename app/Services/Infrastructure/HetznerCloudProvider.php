<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class HetznerCloudProvider implements ServerProvider
{
    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer
    {
        $type = $options['server_type'] ?? config()->string('lifna.hetzner.default_server_type');
        $location = $options['location'] ?? config()->string('lifna.hetzner.default_location');
        $sshKeys = array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.hetzner.ssh_keys')))));

        $payload = [
            'name' => 'lifna-' . $server->slug,
            'server_type' => $type,
            'location' => $location,
            'image' => config()->string('lifna.hetzner.image'),
            'user_data' => $cloudInit,
            'labels' => ['lifna-role' => 'pod', 'lifna-server-id' => (string) $server->id, 'lifna-pool' => $server->pool],
            'public_net' => ['enable_ipv4' => true, 'enable_ipv6' => true],
            'start_after_create' => true,
        ];
        if ($sshKeys !== []) {
            $payload['ssh_keys'] = $sshKeys;
        }

        $response = $this->client()->post('/servers', $payload);
        $this->assertOk($response, 'create the server');

        $id = $response->json('server.id');
        if (! is_int($id) && ! is_string($id)) {
            throw new ServerProviderException('Hetzner returned no server id.');
        }
        $ipv4 = $response->json('server.public_net.ipv4.ip');
        $ipv6 = $response->json('server.public_net.ipv6.ip');

        return new ProvisionedServer(
            providerServerId: (string) $id,
            location: $location,
            serverType: $type,
            ipv4: is_string($ipv4) ? $ipv4 : null,
            ipv6: is_string($ipv6) ? $ipv6 : null,
        );
    }

    public function destroyServer(Server $server): void
    {
        if ($server->provider_server_id === null) {
            return;
        }

        $response = $this->client()->delete('/servers/' . rawurlencode($server->provider_server_id));
        if ($response->status() === 404) {
            return;
        }
        $this->assertOk($response, 'delete the server');
    }

    private function client(): PendingRequest
    {
        $token = config('lifna.hetzner.api_token');
        if (! is_string($token) || $token === '') {
            throw new ServerProviderException('LIFNA_HETZNER_API_TOKEN is not set.');
        }

        return Http::baseUrl(config()->string('lifna.hetzner.api_url'))
            ->withToken($token)
            ->acceptJson()
            ->timeout(30);
    }

    private function assertOk(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $message = $response->json('error.message');
        $code = $response->json('error.code');
        throw new ServerProviderException(sprintf(
            'Hetzner could not %s (%d %s): %s',
            $what,
            $response->status(),
            is_string($code) ? $code : 'error',
            is_string($message) ? $message : 'no details',
        ));
    }
}
