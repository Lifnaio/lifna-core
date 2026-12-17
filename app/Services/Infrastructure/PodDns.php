<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Keeps an A record in Bunny DNS for every environment hostname a Pod serves. Per-host records rather than a
 * wildcard, because production and previews can live on different Pods and a wildcard only points at one.
 */
class PodDns
{
    private const int TYPE_A = 0;

    public function enabled(): bool
    {
        return config('lifna.pod.dns') === 'bunny' && filled(config('lifna.bunny.api_key'));
    }

    /** Points the host at the Pod, replacing any A record it had. Returns false when DNS isn't managed or it failed. */
    public function point(string $host, Server $server): bool
    {
        if (! $this->enabled() || blank($server->public_ipv4)) {
            return false;
        }

        try {
            [$zoneId, $name, $records] = $this->locate($host);
            $existing = array_values(array_filter($records, fn (array $r): bool => $r['Type'] === self::TYPE_A && strcasecmp((string) $r['Name'], $name) === 0));
            $keep = false;
            foreach ($existing as $record) {
                if ($record['Value'] === $server->public_ipv4 && ! $keep) {
                    $keep = true;

                    continue;
                }
                $this->deleteRecord($zoneId, $record['Id']);
            }
            if (! $keep) {
                $response = $this->client()->put("/dnszone/{$zoneId}/records", [
                    'Type' => self::TYPE_A,
                    'Name' => $name,
                    'Value' => $server->public_ipv4,
                    'Ttl' => config()->integer('lifna.pod.dns_ttl'),
                ]);
                if (! $response->successful()) {
                    throw new RuntimeException("Bunny DNS refused the record for {$host} ({$response->status()}).");
                }
            }
        } catch (RuntimeException|ConnectionException $e) {
            Log::warning('[POD DNS] Could not point host at Pod', ['host' => $host, 'server' => $server->slug, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }

    /** Removes the host's A record if it still points at this Pod, so a host that moved elsewhere keeps working. */
    public function remove(string $host, Server $server): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            [$zoneId, $name, $records] = $this->locate($host);
            foreach ($records as $record) {
                if ($record['Type'] === self::TYPE_A && strcasecmp($record['Name'], $name) === 0 && $record['Value'] === $server->public_ipv4) {
                    $this->deleteRecord($zoneId, $record['Id']);
                }
            }
        } catch (RuntimeException|ConnectionException $e) {
            Log::warning('[POD DNS] Could not remove host', ['host' => $host, 'server' => $server->slug, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The zone that holds the host, the record name within it and the zone's records.
     *
     * @return array{0: int, 1: string, 2: list<array{Id: int, Type: int, Name: string, Value: string}>}
     */
    private function locate(string $host): array
    {
        $host = strtolower(rtrim($host, '.'));
        $domain = collect([config('lifna.domain'), config('lifna.test_site_domain'), config('lifna.pod.domain')])
            ->filter(fn ($d): bool => is_string($d) && $d !== '' && str_ends_with($host, '.' . strtolower($d)))
            ->sortByDesc(fn (string $d): int => strlen($d))
            ->first();
        if (! is_string($domain)) {
            throw new RuntimeException("{$host} is not under a domain Lifna manages.");
        }
        $domain = strtolower($domain);

        // Some cache stores hand an integer back as a string.
        $zoneId = (int) Cache::remember("lifna.pod_dns.zone.{$domain}", now()->addDay(), function () use ($domain): int {
            $response = $this->client()->get('/dnszone', ['search' => $domain]);
            $items = $response->json('Items');
            $zone = collect(is_array($items) ? $items : [])->first(fn (mixed $z): bool => is_array($z) && is_string($z['Domain'] ?? null) && strtolower($z['Domain']) === $domain);
            if (! $response->successful() || ! is_array($zone)) {
                throw new RuntimeException("{$domain} is not a zone in Bunny DNS.");
            }

            return is_numeric($zone['Id'] ?? null) ? (int) $zone['Id'] : throw new RuntimeException("Bunny DNS returned no id for {$domain}.");
        });

        $response = $this->client()->get("/dnszone/{$zoneId}");
        if (! $response->successful()) {
            Cache::forget("lifna.pod_dns.zone.{$domain}");
            throw new RuntimeException("Could not read the {$domain} zone from Bunny DNS ({$response->status()}).");
        }
        $records = [];
        foreach ((array) ($response->json('Records') ?? []) as $r) {
            if (is_array($r) && is_numeric($r['Id'] ?? null) && is_numeric($r['Type'] ?? null) && is_string($r['Name'] ?? null) && is_string($r['Value'] ?? null)) {
                $records[] = ['Id' => (int) $r['Id'], 'Type' => (int) $r['Type'], 'Name' => $r['Name'], 'Value' => $r['Value']];
            }
        }

        return [$zoneId, substr($host, 0, -strlen('.' . $domain)), $records];
    }

    private function deleteRecord(int $zoneId, int $recordId): void
    {
        $response = $this->client()->delete("/dnszone/{$zoneId}/records/{$recordId}");
        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException("Bunny DNS would not delete record {$recordId} ({$response->status()}).");
        }
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim(config()->string('lifna.bunny.base_url'), '/'))
            ->withHeaders(['AccessKey' => config()->string('lifna.bunny.api_key')])
            ->acceptJson()
            ->timeout(config()->integer('lifna.bunny.timeout'));
    }
}
