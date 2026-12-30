<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\OperatorSshKey;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * OVHcloud Public Cloud instances. Servers and their firewall use API v2, the only one with security groups; stock,
 * prices and scheduled backups exist only in v1.
 */
class OvhCloudProvider implements AssignsAddressLater, ServerProvider
{
    // Shared "Discovery" instances, and the current general purpose and compute ranges. The number is the memory in GB.
    private const string SIZES = '/^(d2|b3|c3)-(\d+)$/';

    private const int HOURS_A_MONTH = 730;

    private const int BACKUPS_KEPT = 7;

    public function createServer(Server $server, string $cloudInit, array $options = []): ProvisionedServer
    {
        $size = $options['server_type'] ?? config()->string('lifna.ovhcloud.default_size');
        $region = $options['location'] ?? config()->string('lifna.ovhcloud.default_region');

        $response = $this->client()->post($this->v2('/compute/instance'), ['targetSpec' => [
            'name' => 'lifna-' . $server->slug,
            'flavor' => ['id' => $this->flavorId($size, $region)],
            'image' => ['id' => $this->imageId($region)],
            'location' => ['region' => $region],
            'networks' => [['autoAssignPublicIp' => true]],
            'securityGroups' => [['id' => $this->ensureFirewall($region)]],
            'userData' => base64_encode($cloudInit . $this->sshAccess()),
        ]]);
        $this->assertOk($response, 'create the server');

        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new ServerProviderException('OVHcloud returned no server id.');
        }

        // Its address and backups follow once it has booted: see FinishOvhServerJob.
        return new ProvisionedServer(providerServerId: $id, location: $region, serverType: $size, ipv4: null, ipv6: null);
    }

    /**
     * OVHcloud takes one SSH key per server and its images only let "ubuntu" log in, so every key goes in through
     * cloud-init instead, for root, as Lifna's other servers have it.
     */
    private function sshAccess(): string
    {
        $keys = [app(PlatformSshKeyService::class)->current()->public_key, ...OperatorSshKey::all()->map(fn (OperatorSshKey $key): string => $key->public_key)->all()];

        return "disable_root: false\nssh_authorized_keys:\n"
            . implode('', array_map(fn (string $key): string => '  - ' . json_encode(trim($key), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n", $keys));
    }

    /** Flavor and image ids differ in every region, so both are looked up by name. */
    private function flavorId(string $size, string $region): string
    {
        foreach ($this->pages($this->v2('/reference/instance/flavor'), ['region' => $region], 'list the server sizes') as $flavor) {
            if (($flavor['name'] ?? null) === $size && is_string($flavor['id'] ?? null)) {
                return $flavor['id'];
            }
        }

        throw new ServerProviderException("OVHcloud has no {$size} in {$region}.");
    }

    private function imageId(string $region): string
    {
        $name = config()->string('lifna.ovhcloud.image');
        foreach ($this->pages($this->v2('/reference/instance/image'), ['region' => $region], 'list the images') as $image) {
            if (($image['name'] ?? null) === $name && is_string($image['id'] ?? null)) {
                return $image['id'];
            }
        }

        throw new ServerProviderException("OVHcloud has no \"{$name}\" image in {$region}.");
    }

    /**
     * The region's "lifna-pods" security group, created on first use: SSH, HTTP, HTTPS and ping in. OVHcloud adds the
     * rule that lets everything out by itself.
     */
    private function ensureFirewall(string $region): string
    {
        $rules = $this->firewallRules();
        foreach ($this->pages($this->v2('/securityGroup'), [], 'look up the Pod firewall') as $group) {
            $spec = is_array($group['targetSpec'] ?? null) ? $group['targetSpec'] : [];
            if (($spec['name'] ?? null) !== PodFirewall::NAME) {
                continue;
            }
            if ((data_get($spec, 'location.region') ?? data_get($group, 'currentState.location.region')) !== $region) {
                continue;
            }
            if (! is_string($group['id'] ?? null)) {
                continue;
            }
            // Shared by every Pod in the region, so a narrowed LIFNA_POD_SSH_SOURCES reaches existing servers too.
            if ($this->comparable((array) ($spec['rules'] ?? [])) !== $this->comparable($rules)) {
                $this->assertOk($this->client()->put($this->v2('/securityGroup/' . rawurlencode($group['id'])), [
                    'checksum' => $group['checksum'] ?? '',
                    'targetSpec' => ['name' => PodFirewall::NAME, 'description' => 'Lifna servers', 'rules' => $rules],
                ]), 'update the Pod firewall rules');
            }

            return $this->waitForFirewall($group['id']);
        }

        $created = $this->client()->post($this->v2('/securityGroup'), ['targetSpec' => [
            'name' => PodFirewall::NAME, 'description' => 'Lifna servers', 'location' => ['region' => $region], 'rules' => $rules,
        ]]);
        $this->assertOk($created, 'create the Pod firewall');
        $id = $created->json('id');
        if (! is_string($id) || $id === '') {
            throw new ServerProviderException('OVHcloud returned no firewall id.');
        }

        return $this->waitForFirewall($id);
    }

    /** @return list<array<string, int|string>> */
    private function firewallRules(): array
    {
        $rules = [];
        foreach (PodFirewall::inbound() as $rule) {
            foreach ($rule['sources'] as $source) {
                $ipv6 = str_contains($source, ':');
                $rules[] = [
                    'direction' => 'INGRESS',
                    'ethernetType' => $ipv6 ? 'IPV6' : 'IPV4',
                    'protocol' => $ipv6 && $rule['protocol'] === 'icmp' ? 'ICMPV6' : strtoupper($rule['protocol']),
                    ...($rule['port'] !== null ? ['portRangeMin' => (int) $rule['port'], 'portRangeMax' => (int) $rule['port']] : []),
                    'remoteIpPrefix' => $source,
                    'description' => $rule['description'],
                ];
            }
        }

        return $rules;
    }

    /**
     * @param  array<mixed>  $rules
     * @return list<string>
     */
    private function comparable(array $rules): array
    {
        $keys = array_map(fn (mixed $rule): string => implode('|', array_map(
            fn (string $field): string => is_array($rule) && is_scalar($rule[$field] ?? null) ? (string) $rule[$field] : '',
            ['direction', 'ethernetType', 'protocol', 'portRangeMin', 'portRangeMax', 'remoteIpPrefix'],
        )), $rules);
        sort($keys);

        return $keys;
    }

    /** A new server refuses a firewall that isn't ready. It takes seconds, and an admin is waiting, so give up early. */
    private function waitForFirewall(string $id): string
    {
        for ($i = 0; $i < 10; $i++) {
            $group = $this->client()->get($this->v2('/securityGroup/' . rawurlencode($id)));
            $this->assertOk($group, 'look up the Pod firewall');
            if ($group->json('resourceStatus') === 'READY') {
                return $id;
            }
            $this->assertNotFailed($group, 'set up the Pod firewall');
            Sleep::for(2)->seconds();
        }
        throw new ServerProviderException('OVHcloud is still setting up the Pod firewall. Try again in a minute.');
    }

    /** Whether the server has been built. Throws when OVHcloud gave up on it. */
    public function isBuilt(Server $server): bool
    {
        $instance = $this->instance($server);
        $this->assertNotFailed($instance, 'create the server');

        return $instance->json('resourceStatus') === 'READY';
    }

    /** Daily whole-server backups, the last seven kept. They can only be scheduled for a server that is already built. */
    public function turnOnBackups(Server $server): void
    {
        $id = $this->idOf($server);
        if ($this->backupSchedules($server) !== []) {
            return;
        }
        $this->assertOk($this->client()->post($this->schedulesPath($server), [
            'name' => $this->backupName($id),
            'instanceId' => $id,
            'cron' => ($server->id % 60) . ' 2 * * *',
            'rotation' => self::BACKUPS_KEPT,
        ]), 'turn on daily backups');
    }

    public function destroyServer(Server $server): void
    {
        if ($server->provider_server_id === null) {
            return;
        }
        // The schedule and the backups it made outlive the server and would go on being charged for.
        foreach ($this->backupSchedules($server) as $schedule) {
            $this->assertGone($this->client()->delete($this->schedulesPath($server) . '/' . rawurlencode($schedule)), 'turn off daily backups');
        }
        $this->assertGone($this->client()->delete($this->v2('/compute/instance/' . rawurlencode($server->provider_server_id))), 'delete the server');

        // The server is gone by now, so a backup that can't be removed is logged rather than failing the whole deletion.
        try {
            foreach ($this->pages($this->v2('/compute/snapshot'), ['instanceId' => $server->provider_server_id], 'list the server backups') as $snapshot) {
                $name = data_get($snapshot, 'currentState.name') ?? data_get($snapshot, 'targetSpec.name');
                if (is_string($name) && str_starts_with($name, $this->backupName($server->provider_server_id)) && is_string($snapshot['id'] ?? null)) {
                    $this->assertGone($this->client()->delete($this->v2('/compute/snapshot/' . rawurlencode($snapshot['id']))), 'delete a server backup');
                }
            }
        } catch (\Throwable $e) {
            Log::error('Backups of a deleted OVHcloud server may still be charged for', ['server' => $server->slug, 'provider_id' => $server->provider_server_id, 'error' => $e->getMessage()]);
        }
    }

    /** @return list<string> */
    private function backupSchedules(Server $server): array
    {
        $response = $this->client()->get($this->schedulesPath($server));
        $this->assertOk($response, 'look up the backup schedule');
        $ids = [];
        foreach ((array) $response->json() as $schedule) {
            if (is_array($schedule) && ($schedule['instanceId'] ?? null) === $server->provider_server_id && is_string($schedule['id'] ?? null)) {
                $ids[] = $schedule['id'];
            }
        }

        return $ids;
    }

    private function schedulesPath(Server $server): string
    {
        return $this->v1('/region/' . rawurlencode((string) $server->provider_location) . '/workflow/backup');
    }

    /** Named after the server's own id, so deleting one server never matches another's backups. */
    private function backupName(string $id): string
    {
        return 'lifna-backup-' . $id;
    }

    /**
     * OVHcloud shuts the server down, moves it and starts it again as one step. The disk grows to the new size's, so
     * unlike at the other providers there is no way back down.
     */
    public function resizeServer(Server $server, string $serverType): void
    {
        $instance = $this->instance($server);
        $spec = (array) $instance->json('targetSpec');
        // An update replaces everything: a network or firewall missing from it is detached, which would cut the server off.
        if (($spec['networks'] ?? []) === [] || ($spec['securityGroups'] ?? []) === [] || ! is_array($spec['image'] ?? null)) {
            throw new ServerProviderException("OVHcloud didn't say how {$server->name} is connected, so Lifna left it as it was.");
        }
        $flavor = $this->flavorId($serverType, (string) $server->provider_location);
        $path = $this->v2('/compute/instance/' . rawurlencode($this->idOf($server)));
        // User data is left out on purpose: sending it again reinstalls the server.
        $this->assertOk($this->client()->put($path, ['checksum' => $instance->json('checksum'), 'targetSpec' => [
            'name' => $spec['name'] ?? 'lifna-' . $server->slug,
            'flavor' => ['id' => $flavor],
            'image' => $spec['image'],
            'networks' => $spec['networks'],
            'volumes' => $spec['volumes'] ?? [],
            'shares' => $spec['shares'] ?? [],
            'powerState' => 'ACTIVE',
            'securityGroups' => $spec['securityGroups'],
        ]]), 'change the server size');

        for ($i = 0; $i < 300; $i++) {
            $instance = $this->instance($server);
            $this->assertNotFailed($instance, 'change the server size');
            if ($instance->json('resourceStatus') === 'READY' && $instance->json('currentState.flavor.id') === $flavor) {
                return;
            }
            Sleep::for(5)->seconds();
        }
        throw new ServerProviderException('OVHcloud did not finish trying to change the server size in time.');
    }

    public function resizeGrowsDisk(): bool
    {
        return true;
    }

    /** @return array{ipv4: ?string, ipv6: ?string} */
    public function addresses(Server $server): array
    {
        $found = ['ipv4' => null, 'ipv6' => null];
        if ($server->provider_server_id === null) {
            return $found;
        }
        foreach ((array) $this->instance($server)->json('currentState.networks', []) as $network) {
            // The public interface is the one without a network id.
            if (! is_array($network)) {
                continue;
            }
            if (($network['id'] ?? '') !== '') {
                continue;
            }
            foreach ((array) ($network['addresses'] ?? []) as $address) {
                if (is_array($address) && is_string($address['ip'] ?? null)) {
                    $found[str_contains($address['ip'], ':') ? 'ipv6' : 'ipv4'] ??= $address['ip'];
                }
            }
        }

        return $found;
    }

    public function sizeAvailable(string $serverType, string $location): ?bool
    {
        $flavors = $this->client()->get($this->v1('/flavor'), ['region' => $location]);
        $this->assertOk($flavors, 'look up the server size');
        foreach ((array) $flavors->json() as $flavor) {
            if (is_array($flavor) && ($flavor['name'] ?? null) === $serverType) {
                return is_bool($flavor['available'] ?? null) ? $flavor['available'] : null;
            }
        }

        return null;
    }

    public function configured(): bool
    {
        foreach (['client_id', 'client_secret', 'project_id'] as $key) {
            if (! filled(config("lifna.ovhcloud.{$key}"))) {
                return false;
            }
        }

        return true;
    }

    public function catalogue(): array
    {
        return Cache::remember('lifna.ovhcloud.catalogue', now()->addHour(), function (): array {
            $flavors = $this->client()->get($this->v1('/flavor'));
            $this->assertOk($flavors, 'list the server sizes');
            [$currency, $hourly, $diskHourly] = $this->prices();
            $regions = $this->regions();
            $offered = array_column($regions, 'name');

            $types = $monthly = $backups = [];
            foreach ((array) $flavors->json() as $flavor) {
                if (! is_array($flavor)) {
                    continue;
                }
                if (! is_string($flavor['name'] ?? null)) {
                    continue;
                }
                if (! is_string($flavor['region'] ?? null)) {
                    continue;
                }
                if (($flavor['available'] ?? false) !== true) {
                    continue;
                }
                if (! in_array($flavor['region'], $offered, true)) {
                    continue;
                }
                if (preg_match(self::SIZES, $flavor['name'], $parts) !== 1) {
                    continue;
                }
                $plan = data_get($flavor, 'planCodes.hourly');
                if (! is_string($plan)) {
                    continue;
                }
                if (! isset($hourly[$plan])) {
                    continue;
                }
                $disk = is_numeric($flavor['disk'] ?? null) ? (int) $flavor['disk'] : 0;
                // Local zones and three-zone regions end their plan codes in their own suffix, and price extras apart.
                $zone = (string) preg_replace('/^.*?\.consumption/', '', $plan);
                $address = $hourly['publicip.ip.hour.consumption' . $zone] ?? $hourly['publicip.ip.hour.consumption'] ?? null;
                $backup = $hourly['snapshot.consumption' . $zone] ?? $hourly['snapshot.consumption'] ?? null;
                if ($address === null || $backup === null) {
                    throw new ServerProviderException('OVHcloud\'s price list no longer says what an IPv4 address or a backup costs.');
                }
                $types[$flavor['name']] ??= [
                    'name' => $flavor['name'],
                    'label' => strtoupper($flavor['name']),
                    'cores' => is_numeric($flavor['vcpus'] ?? null) ? (int) $flavor['vcpus'] : 0,
                    'memory_gb' => (float) $parts[2],
                    'disk_gb' => $disk,
                    'architecture' => 'x86',
                    'family' => match ($parts[1]) {
                        'd2' => 'Shared vCPU',
                        'c3' => 'Compute, more vCPU for the memory',
                        default => 'General purpose',
                    },
                ];
                $monthly[$flavor['name']][$flavor['region']] = number_format(($hourly[$plan] + $disk * ($diskHourly[$plan] ?? 0.0) + $address) * self::HOURS_A_MONTH, 2, '.', '');
                // Charged by the space backups take up, which nobody knows in advance, so this is the most it can be.
                $backups[$flavor['name']][$flavor['region']] = $disk * self::BACKUPS_KEPT * $backup * self::HOURS_A_MONTH;
            }
            $priced = [];
            foreach ($types as $name => $type) {
                $byRegion = $monthly[$name] ?? [];
                $type['monthly_backups'] = $backups[$name] ?? [];
                $priced[] = match ($currency) {
                    'GBP' => [...$type, 'monthly_gbp' => $byRegion],
                    'USD' => [...$type, 'monthly_usd' => $byRegion],
                    default => [...$type, 'monthly_eur' => $byRegion],
                };
            }
            usort($priced, fn (array $a, array $b): int => [$a['cores'], $a['memory_gb']] <=> [$b['cores'], $b['memory_gb']]);

            return ['locations' => $regions, 'server_types' => $priced];
        });
    }

    /**
     * The project's regions, without local zones: OVHcloud can't schedule backups there.
     *
     * @return list<array{name: string, city: string, country: string}>
     */
    private function regions(): array
    {
        $regions = [];
        foreach ($this->pages($this->v2('/reference/region'), [], 'list the regions') as $region) {
            if (is_string($region['name'] ?? null) && ($region['status'] ?? null) === 'ENABLED'
                && ($region['activated'] ?? true) !== false && ($region['type'] ?? null) !== 'LOCAL-ZONE') {
                $regions[] = [
                    'name' => $region['name'],
                    'city' => is_string($region['datacenterName'] ?? null) && $region['datacenterName'] !== '' ? $region['datacenterName'] : $region['name'],
                    'country' => is_string($region['country'] ?? null) ? strtoupper($region['country']) : '',
                ];
            }
        }

        return $regions;
    }

    /**
     * Hourly prices before VAT by plan code, from OVHcloud's public price list, in the account's currency. Then what each
     * server plan is charged for a GB of its local disk, which some ranges include for free.
     *
     * @return array{string, array<string, float>, array<string, float>}
     */
    private function prices(): array
    {
        $list = $this->http()->get('/v1/order/catalog/public/cloud', ['ovhSubsidiary' => config()->string('lifna.ovhcloud.subsidiary')]);
        $this->assertOk($list, 'list its prices');
        $currency = $list->json('locale.currencyCode');
        if (! in_array($currency, ['EUR', 'USD', 'GBP'], true)) {
            throw new ServerProviderException('OVHcloud gave prices in a currency Lifna can\'t convert. Check LIFNA_OVHCLOUD_SUBSIDIARY.');
        }

        $prices = $diskPlans = [];
        foreach ((array) $list->json('addons', []) as $addon) {
            if (! is_array($addon)) {
                continue;
            }
            if (! is_string($addon['planCode'] ?? null)) {
                continue;
            }
            foreach ((array) ($addon['addonFamilies'] ?? []) as $family) {
                $diskPlan = data_get($family, 'addons.0');
                if (data_get($family, 'name') === 'local-storage' && is_string($diskPlan)) {
                    $diskPlans[$addon['planCode']] = $diskPlan;
                }
            }
            foreach ((array) ($addon['pricings'] ?? []) as $pricing) {
                if (is_array($pricing) && in_array('consumption', (array) ($pricing['capacities'] ?? []), true) && is_numeric($pricing['price'] ?? null) && $pricing['price'] > 0) {
                    // Prices are whole numbers of a hundred-millionth of the currency.
                    $prices[$addon['planCode']] = (float) $pricing['price'] / 100_000_000;
                    break;
                }
            }
        }

        return [$currency, $prices, array_map(fn (string $plan): float => $prices[$plan] ?? 0.0, $diskPlans)];
    }

    private function instance(Server $server): Response
    {
        $response = $this->client()->get($this->v2('/compute/instance/' . rawurlencode($this->idOf($server))));
        $this->assertOk($response, 'look up the server');

        return $response;
    }

    private function idOf(Server $server): string
    {
        return $server->provider_server_id ?? throw new ServerProviderException("{$server->name} has no OVHcloud server.");
    }

    /**
     * Every row of a v2 list, which hands out its pages through a cursor header.
     *
     * @param  array<string, string>  $query
     * @return list<array<mixed>>
     */
    private function pages(string $path, array $query, string $what): array
    {
        $rows = [];
        $cursor = '';
        do {
            $client = $cursor === '' ? $this->client() : $this->client()->withHeaders(['X-Pagination-Cursor' => $cursor]);
            $response = $client->get($path, $query);
            $this->assertOk($response, $what);
            $rows = [...$rows, ...array_values(array_filter((array) $response->json(), is_array(...)))];
            $next = $response->header('X-Pagination-Cursor-Next');
            $more = $next !== '' && $next !== $cursor;
            $cursor = $next;
        } while ($more);

        return $rows;
    }

    private function v1(string $path): string
    {
        return '/v1/cloud/project/' . rawurlencode(config()->string('lifna.ovhcloud.project_id')) . $path;
    }

    private function v2(string $path): string
    {
        return '/v2/publicCloud/project/' . rawurlencode(config()->string('lifna.ovhcloud.project_id')) . $path;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config()->string('lifna.ovhcloud.api_url'))->acceptJson()->timeout(30);
    }

    private function client(): PendingRequest
    {
        if (! $this->configured()) {
            throw new ServerProviderException('Set LIFNA_OVHCLOUD_CLIENT_ID, LIFNA_OVHCLOUD_CLIENT_SECRET and LIFNA_OVHCLOUD_PROJECT_ID to use OVHcloud.');
        }

        return $this->http()->withToken($this->token());
    }

    /** A service account signs in for an hour at a time. */
    private function token(): string
    {
        $key = 'lifna.ovhcloud.token.' . md5(config()->string('lifna.ovhcloud.client_id') . config()->string('lifna.ovhcloud.client_secret'));
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return Crypt::decryptString($cached);
        }

        $response = Http::asForm()->acceptJson()->timeout(30)->post(config()->string('lifna.ovhcloud.token_url'), [
            'grant_type' => 'client_credentials',
            'client_id' => config()->string('lifna.ovhcloud.client_id'),
            'client_secret' => config()->string('lifna.ovhcloud.client_secret'),
            'scope' => 'all',
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new ServerProviderException("OVHcloud refused Lifna's service account ({$response->status()}). Check LIFNA_OVHCLOUD_CLIENT_ID and LIFNA_OVHCLOUD_CLIENT_SECRET.");
        }
        $lifetime = $response->json('expires_in');
        Cache::put($key, Crypt::encryptString($token), max(60, (is_numeric($lifetime) ? (int) $lifetime : 3600) - 300));

        return $token;
    }

    /** v2 answers straight away and does the work afterwards, so a failure shows up on the resource. */
    private function assertNotFailed(Response $resource, string $what): void
    {
        if ($resource->json('resourceStatus') !== 'ERROR') {
            return;
        }
        $messages = array_filter((array) $resource->json('currentTasks.*.errors.*.message', []), is_string(...));
        throw new ServerProviderException("OVHcloud could not {$what}: " . (implode('; ', $messages) ?: 'no details'));
    }

    private function assertGone(Response $response, string $what): void
    {
        if ($response->status() !== 404) {
            $this->assertOk($response, $what);
        }
    }

    private function assertOk(Response $response, string $what): void
    {
        if ($response->successful()) {
            return;
        }
        $message = $response->json('message');
        throw new ServerProviderException(sprintf('OVHcloud could not %s (%d): %s', $what, $response->status(), is_string($message) ? $message : 'no details'));
    }
}
