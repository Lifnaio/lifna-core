<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\OperatorSshKey;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

class DigitalOceanProvider implements AssignsAddressLater, ServerProvider
{
    // DigitalOcean region slugs carry no country, so map the city prefix to one for the picker.
    private const array COUNTRIES = [
        'lon' => 'GB', 'ams' => 'NL', 'fra' => 'DE', 'nyc' => 'US', 'sfo' => 'US', 'atl' => 'US',
        'tor' => 'CA', 'sgp' => 'SG', 'blr' => 'IN', 'syd' => 'AU',
    ];

    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer
    {
        $size = $options['server_type'] ?? config()->string('lifna.digitalocean.default_size');
        $region = $options['location'] ?? config()->string('lifna.digitalocean.default_region');
        $platform = app(PlatformSshKeyService::class)->current();
        $sshKeys = [
            $this->ensureKey($platform->name, $platform->public_key, $platform->fingerprint_md5),
            ...OperatorSshKey::all()->map(fn (OperatorSshKey $key): string => $this->ensureKey('lifna-' . $key->name, $key->public_key, $key->fingerprint_md5))->all(),
            ...array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.digitalocean.ssh_keys'))))),
        ];

        $payload = [
            'name' => 'lifna-' . $server->slug,
            'region' => $region,
            'size' => $size,
            'image' => config()->string('lifna.digitalocean.image'),
            'user_data' => $cloudInit,
            'ipv6' => true,
            'tags' => ['lifna-pod', 'lifna-server-' . $server->id],
        ];
        $payload['ssh_keys'] = $sshKeys;
        // The firewall applies to every droplet tagged lifna-pod, this one included.
        $this->ensureFirewall();
        if ($options['backups'] ?? false) {
            $payload['backups'] = true;
            $payload['backup_policy'] = ['plan' => 'daily', 'hour' => 2];
        }

        $response = $this->client()->post('/droplets', $payload);
        $this->assertOk($response, 'create the droplet');

        $id = $response->json('droplet.id');
        if (! is_int($id) && ! is_string($id)) {
            throw new ServerProviderException('DigitalOcean returned no droplet id.');
        }

        // A new droplet has no addresses until it boots; addresses() picks them up afterwards.
        return new ProvisionedServer(providerServerId: (string) $id, location: $region, serverType: $size, ipv4: null, ipv6: null);
    }

    /** The team's "lifna-pods" firewall, created on first use and applied by tag: SSH, HTTP, HTTPS and ping in, everything out. */
    private function ensureFirewall(): void
    {
        $everywhere = ['addresses' => ['0.0.0.0/0', '::/0']];
        $inbound = array_map(fn (array $rule): array => [
            'protocol' => $rule['protocol'],
            ...($rule['port'] !== null ? ['ports' => $rule['port']] : []),
            'sources' => ['addresses' => $rule['sources']],
        ], PodFirewall::inbound());
        $body = [
            'name' => PodFirewall::NAME,
            'tags' => ['lifna-pod'],
            'inbound_rules' => $inbound,
            'outbound_rules' => [
                ['protocol' => 'tcp', 'ports' => 'all', 'destinations' => $everywhere],
                ['protocol' => 'udp', 'ports' => 'all', 'destinations' => $everywhere],
                ['protocol' => 'icmp', 'destinations' => $everywhere],
            ],
        ];

        $found = $this->client()->get('/firewalls', ['per_page' => 200]);
        $this->assertOk($found, 'look up the Pod firewall');
        foreach ((array) $found->json('firewalls', []) as $firewall) {
            if (is_array($firewall) && ($firewall['name'] ?? null) === PodFirewall::NAME && is_string($firewall['id'] ?? null)) {
                // Shared by every Pod, so a narrowed LIFNA_POD_SSH_SOURCES reaches existing droplets too.
                $this->assertOk($this->client()->put('/firewalls/' . $firewall['id'], $body), 'update the Pod firewall rules');

                return;
            }
        }

        $this->assertOk($this->client()->post('/firewalls', $body), 'create the Pod firewall');
    }

    /** Adds an SSH key to the DigitalOcean team if it isn't there yet, and returns its fingerprint. */
    private function ensureKey(string $name, string $publicKey, string $fingerprintMd5): string
    {
        $found = $this->client()->get('/account/keys/' . $fingerprintMd5);
        if ($found->successful()) {
            return $fingerprintMd5;
        }
        if ($found->status() !== 404) {
            $this->assertOk($found, "look up the {$name} SSH key");
        }

        $this->assertOk($this->client()->post('/account/keys', ['name' => $name, 'public_key' => $publicKey]), "add the {$name} SSH key");

        return $fingerprintMd5;
    }

    public function destroyServer(Server $server): void
    {
        if ($server->provider_server_id === null) {
            return;
        }

        $response = $this->client()->delete('/droplets/' . rawurlencode($server->provider_server_id));
        if ($response->status() === 404) {
            return;
        }
        $this->assertOk($response, 'delete the droplet');
    }

    public function resizeServer(Server $server, string $serverType): void
    {
        if ($server->provider_server_id === null) {
            throw new ServerProviderException("{$server->name} has no droplet to resize.");
        }
        $path = '/droplets/' . rawurlencode($server->provider_server_id) . '/actions';

        // A graceful shutdown errors when the OS doesn't stop in time; then cut the power instead.
        try {
            $this->waitForAction($this->client()->post($path, ['type' => 'shutdown']), 'shut the droplet down');
        } catch (ServerProviderException) {
            $this->waitForAction($this->client()->post($path, ['type' => 'power_off']), 'power the droplet off');
        }

        try {
            $this->waitForAction($this->client()->post($path, ['type' => 'resize', 'size' => $serverType, 'disk' => false]), 'resize the droplet');
        } finally {
            $this->waitForAction($this->client()->post($path, ['type' => 'power_on']), 'power the droplet on');
        }
    }

    public function resizeGrowsDisk(): bool
    {
        return false;
    }

    private function waitForAction(Response $started, string $what): void
    {
        $this->assertOk($started, $what);
        $id = $started->json('action.id');
        if (! is_int($id) && ! is_string($id)) {
            throw new ServerProviderException("DigitalOcean returned no action id when asked to {$what}.");
        }
        for ($i = 0; $i < 180; $i++) {
            $status = $started->json('action.status');
            if ($i > 0) {
                $response = $this->client()->get('/actions/' . rawurlencode((string) $id));
                $this->assertOk($response, $what);
                $status = $response->json('action.status');
            }
            if ($status === 'completed') {
                return;
            }
            if ($status === 'errored') {
                throw new ServerProviderException("DigitalOcean could not {$what}.");
            }
            Sleep::for(5)->seconds();
        }
        throw new ServerProviderException("DigitalOcean did not finish trying to {$what} in time.");
    }

    /** @return array{ipv4: ?string, ipv6: ?string} */
    public function addresses(Server $server): array
    {
        if ($server->provider_server_id === null) {
            return ['ipv4' => null, 'ipv6' => null];
        }
        $response = $this->client()->get('/droplets/' . rawurlencode($server->provider_server_id));
        $this->assertOk($response, 'look up the droplet');

        $find = function (string $version) use ($response): ?string {
            foreach ((array) $response->json("droplet.networks.{$version}", []) as $network) {
                if (is_array($network) && ($network['type'] ?? null) === 'public' && is_string($network['ip_address'] ?? null)) {
                    return $network['ip_address'];
                }
            }

            return null;
        };

        return ['ipv4' => $find('v4'), 'ipv6' => $find('v6')];
    }

    public function sizeAvailable(string $serverType, string $location): ?bool
    {
        return null;
    }

    public function configured(): bool
    {
        $token = config('lifna.digitalocean.api_token');

        return is_string($token) && $token !== '';
    }

    public function catalogue(): array
    {
        return Cache::remember('lifna.digitalocean.catalogue', now()->addHour(), function (): array {
            $regions = $this->client()->get('/regions', ['per_page' => 200]);
            $this->assertOk($regions, 'list regions');
            $sizes = $this->client()->get('/sizes', ['per_page' => 200]);
            $this->assertOk($sizes, 'list sizes');

            $locationRows = [];
            foreach ((array) $regions->json('regions', []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (! is_string($row['slug'] ?? null)) {
                    continue;
                }
                if (($row['available'] ?? false) !== true) {
                    continue;
                }
                $locationRows[] = [
                    'name' => $row['slug'],
                    'city' => trim((string) preg_replace('/\s+\d+$/', '', is_string($row['name'] ?? null) ? $row['name'] : $row['slug'])),
                    'country' => self::COUNTRIES[substr($row['slug'], 0, 3)] ?? '',
                ];
            }

            $typeRows = [];
            foreach ((array) $sizes->json('sizes', []) as $row) {
                // Only the standard Basic (shared vCPU) and General Purpose (dedicated vCPU) plans, to keep the picker short.
                if (! is_array($row)) {
                    continue;
                }
                if (! is_string($row['slug'] ?? null)) {
                    continue;
                }
                if (($row['available'] ?? false) !== true) {
                    continue;
                }
                if (! preg_match('/^(s|g)-\d+vcpu-\d+gb$/', $row['slug'])) {
                    continue;
                }
                $price = is_numeric($row['price_monthly'] ?? null) ? number_format((float) $row['price_monthly'], 2, '.', '') : null;
                $typeRows[] = [
                    'name' => $row['slug'],
                    // Slugs like s-4vcpu-8gb repeat the specs, so show the plan family instead.
                    'label' => str_starts_with($row['slug'], 'g-') ? 'General' : 'Basic',
                    'cores' => is_numeric($row['vcpus'] ?? null) ? (int) $row['vcpus'] : 0,
                    'memory_gb' => is_numeric($row['memory'] ?? null) ? round((float) $row['memory'] / 1024, 1) : 0.0,
                    'disk_gb' => is_numeric($row['disk'] ?? null) ? (int) $row['disk'] : 0,
                    'architecture' => 'x86',
                    'family' => str_starts_with($row['slug'], 'g-') ? 'Dedicated vCPU' : 'Shared vCPU',
                    'monthly_usd' => $price === null ? [] : array_fill_keys(array_filter((array) ($row['regions'] ?? []), is_string(...)), $price),
                ];
            }
            usort($typeRows, fn (array $a, array $b): int => [$a['cores'], $a['memory_gb']] <=> [$b['cores'], $b['memory_gb']]);

            return ['locations' => $locationRows, 'server_types' => $typeRows];
        });
    }

    private function client(): PendingRequest
    {
        $token = config('lifna.digitalocean.api_token');
        if (! is_string($token) || $token === '') {
            throw new ServerProviderException('LIFNA_DIGITALOCEAN_API_TOKEN is not set.');
        }

        return Http::baseUrl(config()->string('lifna.digitalocean.api_url'))
            ->withToken($token)
            ->acceptJson()
            ->timeout(30);
    }

    private function assertOk(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $message = $response->json('message');
        $code = $response->json('id');
        throw new ServerProviderException(sprintf(
            'DigitalOcean could not %s (%d %s): %s',
            $what,
            $response->status(),
            is_string($code) ? $code : 'error',
            is_string($message) ? $message : 'no details',
        ));
    }
}
