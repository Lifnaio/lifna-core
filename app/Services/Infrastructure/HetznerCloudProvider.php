<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\OperatorSshKey;
use App\Models\Server;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

class HetznerCloudProvider implements ServerProvider
{
    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer
    {
        $type = $options['server_type'] ?? config()->string('lifna.hetzner.default_server_type');
        $location = $options['location'] ?? config()->string('lifna.hetzner.default_location');
        $platform = app(PlatformSshKeyService::class)->current();
        $sshKeys = [
            $this->ensureKey($platform->name, $platform->public_key, $platform->fingerprint_md5),
            ...OperatorSshKey::all()->map(fn (OperatorSshKey $key): int => $this->ensureKey('lifna-' . $key->name, $key->public_key, $key->fingerprint_md5))->all(),
            ...array_values(array_filter(array_map(trim(...), explode(',', config()->string('lifna.hetzner.ssh_keys'))))),
        ];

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
        $payload['ssh_keys'] = $sshKeys;
        $payload['firewalls'] = [['firewall' => $this->ensureFirewall()]];

        $response = $this->client()->post('/servers', $payload);
        $this->assertOk($response, 'create the server');

        $id = $response->json('server.id');
        if (! is_int($id) && ! is_string($id)) {
            throw new ServerProviderException('Hetzner returned no server id.');
        }
        // The server already exists, so a refused backup switch is logged rather than failing the create.
        if (($options['backups'] ?? false) && ! $this->client()->post("/servers/{$id}/actions/enable_backup")->successful()) {
            Log::warning('Hetzner refused to turn on backups', ['server' => $server->slug, 'provider_id' => $id]);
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

    /**
     * The project's "lifna-pods" firewall, created on first use: SSH, HTTP, HTTPS and ping in, everything out.
     * Docker-published ports skip the Pod's own ufw, so this is what actually keeps the rest closed.
     */
    private function ensureFirewall(): int
    {
        $rules = array_map(fn (array $rule): array => array_filter([
            'direction' => 'in',
            'protocol' => $rule['protocol'],
            'port' => $rule['port'],
            'source_ips' => $rule['sources'],
            'description' => $rule['description'],
        ], fn ($value): bool => $value !== null), PodFirewall::inbound());

        $found = $this->client()->get('/firewalls', ['name' => PodFirewall::NAME]);
        $this->assertOk($found, 'look up the Pod firewall');
        $id = $found->json('firewalls.0.id');
        if (is_int($id)) {
            // The firewall is shared by every Pod, so a narrowed LIFNA_POD_SSH_SOURCES reaches existing servers too.
            $this->assertOk($this->client()->post("/firewalls/{$id}/actions/set_rules", ['rules' => $rules]), 'update the Pod firewall rules');

            return $id;
        }

        $created = $this->client()->post('/firewalls', ['name' => PodFirewall::NAME, 'labels' => ['lifna-role' => 'pod'], 'rules' => $rules]);
        $this->assertOk($created, 'create the Pod firewall');
        $id = $created->json('firewall.id');
        if (! is_int($id)) {
            throw new ServerProviderException('Hetzner returned no firewall id.');
        }

        return $id;
    }

    /** Adds an SSH key to the Hetzner project if it isn't there yet, and returns its id. */
    private function ensureKey(string $name, string $publicKey, string $fingerprintMd5): int
    {
        $found = $this->client()->get('/ssh_keys', ['fingerprint' => $fingerprintMd5]);
        $this->assertOk($found, "look up the {$name} SSH key");
        $id = $found->json('ssh_keys.0.id');
        if (is_int($id)) {
            return $id;
        }

        $created = $this->client()->post('/ssh_keys', ['name' => $name, 'public_key' => $publicKey]);
        // Someone already has a key by this name in the project, so keep both apart by fingerprint.
        if ($created->status() === 409) {
            $created = $this->client()->post('/ssh_keys', ['name' => $name . '-' . substr(str_replace(':', '', $fingerprintMd5), 0, 8), 'public_key' => $publicKey]);
        }
        $this->assertOk($created, "add the {$name} SSH key");
        $id = $created->json('ssh_key.id');
        if (! is_int($id)) {
            throw new ServerProviderException('Hetzner returned no SSH key id.');
        }

        return $id;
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

    public function resizeServer(Server $server, string $serverType): void
    {
        if ($server->provider_server_id === null) {
            throw new ServerProviderException("{$server->name} has no Hetzner server to resize.");
        }
        $path = '/servers/' . rawurlencode($server->provider_server_id);

        $shutdown = $this->client()->post("{$path}/actions/shutdown");
        $this->assertOk($shutdown, 'shut the server down');
        // A graceful shutdown only sends ACPI, so give the OS a couple of minutes, then cut the power.
        if (! $this->waitForStatus($path, 'off', 24)) {
            $this->waitForAction($this->client()->post("{$path}/actions/poweroff"), 'power the server off');
        }

        try {
            $this->waitForAction(
                $this->client()->post("{$path}/actions/change_type", ['server_type' => $serverType, 'upgrade_disk' => false]),
                'change the server type',
            );
        } finally {
            $this->waitForAction($this->client()->post("{$path}/actions/poweron"), 'power the server on');
        }
    }

    public function resizeGrowsDisk(): bool
    {
        return false;
    }

    private function waitForStatus(string $path, string $status, int $attempts): bool
    {
        for ($i = 0; $i < $attempts; $i++) {
            $response = $this->client()->get($path);
            $this->assertOk($response, 'look up the server');
            if ($response->json('server.status') === $status) {
                return true;
            }
            Sleep::for(5)->seconds();
        }

        return false;
    }

    private function waitForAction(Response $started, string $what): void
    {
        $this->assertOk($started, $what);
        $id = $started->json('action.id');
        if (! is_int($id) && ! is_string($id)) {
            throw new ServerProviderException("Hetzner returned no action id when asked to {$what}.");
        }
        // Resizing a large server can take several minutes; 15 minutes is well past Hetzner's slowest.
        for ($i = 0; $i < 180; $i++) {
            $status = $started->json('action.status');
            if ($i > 0) {
                $response = $this->client()->get('/servers/actions/' . rawurlencode((string) $id));
                $this->assertOk($response, $what);
                $status = $response->json('action.status');
                if ($status === 'error') {
                    $message = $response->json('action.error.message');
                    throw new ServerProviderException("Hetzner could not {$what}: " . (is_string($message) ? $message : 'no details'));
                }
            }
            if ($status === 'success') {
                return;
            }
            Sleep::for(5)->seconds();
        }
        throw new ServerProviderException("Hetzner did not finish trying to {$what} in time.");
    }

    public function sizeAvailable(string $serverType, string $location): ?bool
    {
        $response = $this->client()->get('/server_types', ['name' => $serverType]);
        $this->assertOk($response, 'look up the server type');
        foreach ((array) $response->json('server_types.0.locations', []) as $row) {
            if (is_array($row) && ($row['name'] ?? null) === $location) {
                return is_bool($row['available'] ?? null) ? $row['available'] : null;
            }
        }

        return null;
    }

    public function configured(): bool
    {
        $token = config('lifna.hetzner.api_token');

        return is_string($token) && $token !== '';
    }

    /**
     * Sizes and locations to offer when creating a Pod, cached because they rarely change.
     *
     * @return array{locations: list<array{name: string, city: string, country: string}>, server_types: list<array{name: string, family: string, cores: int, memory_gb: float, disk_gb: int, architecture: string, monthly_eur: array<string, string>}>}
     */
    public function catalogue(): array
    {
        return Cache::remember('lifna.hetzner.catalogue.net', now()->addHour(), function (): array {
            $locations = $this->client()->get('/locations', ['per_page' => 50]);
            $this->assertOk($locations, 'list locations');
            $types = $this->client()->get('/server_types', ['per_page' => 50]);
            $this->assertOk($types, 'list server types');

            $locationRows = [];
            foreach ((array) $locations->json('locations', []) as $row) {
                if (is_array($row) && is_string($row['name'] ?? null)) {
                    $locationRows[] = ['name' => $row['name'], 'city' => $this->text($row['city'] ?? null), 'country' => $this->text($row['country'] ?? null)];
                }
            }

            $typeRows = [];
            foreach ((array) $types->json('server_types', []) as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (! is_string($row['name'] ?? null)) {
                    continue;
                }
                if (($row['deprecation'] ?? null) !== null) {
                    continue;
                }
                $prices = [];
                foreach ((array) ($row['prices'] ?? []) as $price) {
                    if (is_array($price) && is_string($price['location'] ?? null) && is_array($price['price_monthly'] ?? null)) {
                        $prices[$price['location']] = number_format($this->number($price['price_monthly']['net'] ?? null), 2);
                    }
                }
                $typeRows[] = [
                    'name' => $row['name'],
                    'cores' => (int) $this->number($row['cores'] ?? null),
                    'memory_gb' => $this->number($row['memory'] ?? null),
                    'disk_gb' => (int) $this->number($row['disk'] ?? null),
                    'architecture' => $this->text($row['architecture'] ?? null) ?: 'x86',
                    'family' => str_starts_with($row['name'], 'ccx') ? 'Dedicated vCPU' : 'Shared vCPU',
                    'monthly_eur' => $prices,
                ];
            }
            usort($typeRows, fn (array $a, array $b): int => [$a['cores'], $a['memory_gb']] <=> [$b['cores'], $b['memory_gb']]);

            return ['locations' => $locationRows, 'server_types' => $typeRows];
        });
    }

    /**
     * What Hetzner knows about a server that its agent doesn't report: the image, the month's traffic and its
     * whole-server backups. Called while a page loads, so it gives up after a few seconds.
     *
     * @return array{os: string|null, traffic_out: int|null, traffic_included: int|null, backup_window: string|null, backups: list<array{created: string, status: string, size_gb: float}>}
     */
    public function details(Server $server): array
    {
        $id = $this->idOf($server);
        $found = $this->client()->timeout(5)->get('/servers/' . rawurlencode($id));
        $this->assertOk($found, 'look up the server');
        $images = $this->client()->timeout(5)->get('/images', ['type' => 'backup', 'bound_to' => $id, 'sort' => 'created:desc', 'per_page' => 50]);
        $this->assertOk($images, 'list the server backups');

        $backups = [];
        foreach ((array) $images->json('images', []) as $image) {
            if (is_array($image) && is_string($image['created'] ?? null)) {
                $backups[] = ['created' => $image['created'], 'status' => $this->text($image['status'] ?? null), 'size_gb' => $this->number($image['image_size'] ?? null)];
            }
        }
        $flavor = $this->text($found->json('server.image.os_flavor'));
        $window = $this->text($found->json('server.backup_window'));
        $out = $found->json('server.outgoing_traffic');
        $included = $found->json('server.included_traffic');

        return [
            'os' => in_array($flavor, ['', 'unknown'], true) ? null : trim(ucfirst($flavor) . ' ' . $this->text($found->json('server.image.os_version'))),
            'traffic_out' => is_numeric($out) ? (int) $out : null,
            'traffic_included' => is_numeric($included) ? (int) $included : null,
            'backup_window' => $window === '' ? null : $window,
            'backups' => $backups,
        ];
    }

    /**
     * Network traffic through the server's public interface, in bytes per second.
     *
     * @return array{in: list<array{int, float}>, out: list<array{int, float}>}
     */
    public function networkUsage(Server $server, CarbonInterface $start, CarbonInterface $end, int $stepSeconds): array
    {
        $response = $this->client()->timeout(5)->get('/servers/' . rawurlencode($this->idOf($server)) . '/metrics', [
            'type' => 'network',
            'start' => $start->toIso8601String(),
            'end' => $end->toIso8601String(),
            'step' => $stepSeconds,
        ]);
        $this->assertOk($response, 'read the network use');
        // The series names contain dots, so they can't be reached with a json() path.
        $series = $response->json('metrics.time_series');
        $series = is_array($series) ? $series : [];

        return ['in' => $this->samples($series['network.0.bandwidth.in'] ?? null), 'out' => $this->samples($series['network.0.bandwidth.out'] ?? null)];
    }

    /** @return list<array{int, float}> */
    private function samples(mixed $series): array
    {
        $samples = [];
        foreach (is_array($series) && is_array($series['values'] ?? null) ? $series['values'] : [] as $value) {
            if (is_array($value) && is_numeric($value[0] ?? null) && is_numeric($value[1] ?? null)) {
                $samples[] = [(int) $value[0], (float) $value[1]];
            }
        }

        return $samples;
    }

    private function idOf(Server $server): string
    {
        return $server->provider_server_id ?? throw new ServerProviderException("{$server->name} has no Hetzner server.");
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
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
