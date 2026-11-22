<?php

namespace App\Services;

use App\Models\SiteDomain;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ResendDomainService
{
    public function configured(): bool
    {
        return filled(config('lifna.resend.api_key'));
    }

    /** @return array<string, mixed> */
    public function ensureDomain(SiteDomain $domain): array
    {
        if (! $this->configured()) {
            return $this->markFailed($domain, 'Resend API key is not configured.');
        }

        try {
            $data = null;

            if (filled($domain->resend_domain_id)) {
                $data = $this->retrieveDomain((string) $domain->resend_domain_id);
            }

            if ($data === null) {
                $listed = $this->findDomainByName($domain->domain);
                $listedId = is_scalar($listed['id'] ?? null) ? (string) $listed['id'] : null;
                $data = $listedId ? $this->retrieveDomain($listedId) : null;
            }

            if ($data === null) {
                $data = $this->createDomain($domain->domain);
            }

            return $this->persistDomain($domain, $data);
        } catch (Throwable $e) {
            return $this->markFailed($domain, $e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public function verifyDomain(SiteDomain $domain): array
    {
        $current = $this->ensureDomain($domain);
        $domain->refresh();

        if (! filled($domain->resend_domain_id) || ! $this->configured()) {
            return $current;
        }

        try {
            $response = $this->api()
                ->withBody('{}', 'application/json')
                ->post("/domains/{$domain->resend_domain_id}/verify");
            if ($response->failed()) {
                throw new RuntimeException($this->errorMessage($response->json(), 'Resend domain verification failed.'));
            }

            $data = $this->retrieveDomain((string) $domain->resend_domain_id);
            if ($data === null) {
                $domain->update([
                    'resend_domain_status' => 'pending',
                    'resend_last_checked_at' => now(),
                    'resend_check_error' => null,
                ]);

                $domain->refresh();

                return $domain->toArray();
            }

            return $this->persistDomain($domain, $data);
        } catch (Throwable $e) {
            return $this->markFailed($domain, $e->getMessage());
        }
    }

    /** @return array<string, mixed>|null */
    private function findDomainByName(string $name): ?array
    {
        $response = $this->api()->get('/domains', ['limit' => 100]);
        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not list Resend domains.'));
        }

        $domains = $response->json('data', []);
        if (! is_array($domains)) {
            return null;
        }

        foreach ($domains as $domain) {
            $domainName = is_array($domain) && is_scalar($domain['name'] ?? null) ? (string) $domain['name'] : '';
            if (is_array($domain) && strtolower($domainName) === strtolower($name)) {
                return $this->stringKeyArray($domain);
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function retrieveDomain(string $id): ?array
    {
        $response = $this->api()->get("/domains/{$id}");
        if ($response->status() === 404) {
            return null;
        }
        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not retrieve Resend domain.'));
        }

        $data = $response->json();

        return is_array($data) ? $this->stringKeyArray($data) : null;
    }

    /** @return array<string, mixed> */
    private function createDomain(string $name): array
    {
        $response = $this->api()->post('/domains', [
            'name' => $name,
            'region' => $this->region(),
            'capabilities' => [
                'sending' => 'enabled',
                'receiving' => 'disabled',
            ],
        ]);

        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not create Resend domain.'));
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Resend returned an unexpected domain response.');
        }

        return $this->stringKeyArray($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function persistDomain(SiteDomain $domain, array $data): array
    {
        $domain->update([
            'resend_domain_id' => is_scalar($data['id'] ?? null) ? (string) $data['id'] : $domain->resend_domain_id,
            'resend_domain_status' => is_scalar($data['status'] ?? null) ? (string) $data['status'] : $domain->resend_domain_status,
            'resend_dns_records' => $this->normalizeRecords($data['records'] ?? $domain->resend_dns_records ?? []),
            'resend_last_checked_at' => now(),
            'resend_check_error' => null,
        ]);

        $domain->refresh();

        return $domain->toArray();
    }

    /** @return array<string, mixed> */
    private function markFailed(SiteDomain $domain, string $message): array
    {
        $domain->update([
            'resend_domain_status' => 'failed',
            'resend_last_checked_at' => now(),
            'resend_check_error' => $message,
        ]);

        $domain->refresh();

        return $domain->toArray();
    }

    /** @return array<int, array{record: mixed, type: mixed, name: mixed, value: mixed, priority: mixed, ttl: mixed, status: mixed}> */
    private function normalizeRecords(mixed $records): array
    {
        if (! is_array($records)) {
            return [];
        }

        return collect($records)
            ->filter(fn (mixed $record): bool => is_array($record))
            ->map(fn (array $record): array => [
                'record' => $record['record'] ?? null,
                'type' => $record['type'] ?? null,
                'name' => $record['name'] ?? null,
                'value' => $record['value'] ?? null,
                'priority' => $record['priority'] ?? null,
                'ttl' => $record['ttl'] ?? null,
                'status' => $record['status'] ?? null,
            ])
            ->values()
            ->all();
    }

    private function api(): PendingRequest
    {
        $apiKey = config('lifna.resend.api_key');
        $baseUrl = config('lifna.resend.base_url', 'https://api.resend.com');

        return Http::withToken(is_scalar($apiKey) ? (string) $apiKey : '')
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->baseUrl(rtrim(is_scalar($baseUrl) ? (string) $baseUrl : 'https://api.resend.com', '/'));
    }

    private function region(): string
    {
        $region = config('lifna.resend.region', 'eu-west-1');

        return is_scalar($region) ? (string) $region : 'eu-west-1';
    }

    private function errorMessage(mixed $body, string $fallback): string
    {
        if (is_array($body)) {
            foreach (['message', 'error'] as $key) {
                if (is_scalar($body[$key] ?? null) && filled($body[$key])) {
                    return (string) $body[$key];
                }
            }
        }

        return $fallback;
    }

    /**
     * @param  array<mixed, mixed>  $data
     * @return array<string, mixed>
     */
    private function stringKeyArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }
}
