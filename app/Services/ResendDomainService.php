<?php

namespace App\Services;

use App\Models\SiteSendingDomain;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class ResendDomainService
{
    public function configured(): bool
    {
        return filled(config('lifna.resend.api_key'));
    }

    // Never adopts a domain that already exists in Lifna's Resend account: another
    // site (or Lifna itself) owns it, and adopting would hand over its verification.
    public function register(SiteSendingDomain $domain): SiteSendingDomain
    {
        if (! $this->configured()) {
            return $this->markFailed($domain, 'Email sending is not configured on this Lifna install.');
        }

        try {
            $response = $this->api()->post('/domains', [
                'name' => $domain->domain,
                'region' => $domain->region,
                'capabilities' => [
                    'sending' => 'enabled',
                    'receiving' => 'disabled',
                ],
            ]);

            if ($response->failed()) {
                throw new RuntimeException($this->errorMessage($response->json(), 'Could not create the sending domain.'));
            }

            $data = $response->json();
            if (! is_array($data)) {
                throw new RuntimeException('Resend returned an unexpected domain response.');
            }

            return $this->persist($domain, $this->stringKeyArray($data));
        } catch (Throwable $e) {
            return $this->markFailed($domain, $e->getMessage());
        }
    }

    public function refresh(SiteSendingDomain $domain): SiteSendingDomain
    {
        if (! filled($domain->resend_domain_id)) {
            return $this->register($domain);
        }
        if (! $this->configured()) {
            return $this->markFailed($domain, 'Email sending is not configured on this Lifna install.');
        }

        try {
            $data = $this->retrieveDomain((string) $domain->resend_domain_id);
            if ($data === null) {
                $domain->update(['resend_domain_id' => null]);

                return $this->register($domain);
            }

            return $this->persist($domain, $data);
        } catch (Throwable $e) {
            return $this->markFailed($domain, $e->getMessage());
        }
    }

    public function verify(SiteSendingDomain $domain): SiteSendingDomain
    {
        if (! filled($domain->resend_domain_id) || $domain->isVerified()) {
            return $this->refresh($domain);
        }
        if (! $this->configured()) {
            return $this->markFailed($domain, 'Email sending is not configured on this Lifna install.');
        }

        try {
            $response = $this->api()
                ->withBody('{}', 'application/json')
                ->post("/domains/{$domain->resend_domain_id}/verify");
            if ($response->status() === 404) {
                $domain->update(['resend_domain_id' => null]);

                return $this->register($domain);
            }
            if ($response->failed()) {
                throw new RuntimeException($this->errorMessage($response->json(), 'Resend could not start verification.'));
            }

            $data = $this->retrieveDomain((string) $domain->resend_domain_id);

            return $this->persist($domain, $data ?? ['status' => 'pending']);
        } catch (Throwable $e) {
            return $this->markFailed($domain, $e->getMessage());
        }
    }

    public function delete(SiteSendingDomain $domain): void
    {
        if (! filled($domain->resend_domain_id) || ! $this->configured()) {
            return;
        }

        $response = $this->api()->delete("/domains/{$domain->resend_domain_id}");
        if ($response->failed() && $response->status() !== 404) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not delete the sending domain from Resend.'));
        }
    }

    /** @return array{id: string, token: string} */
    public function createSendingKey(string $name, string $resendDomainId): array
    {
        $response = $this->api()->post('/api-keys', [
            'name' => $name,
            'permission' => 'sending_access',
            'domain_id' => $resendDomainId,
        ]);

        $id = $response->json('id');
        $token = $response->json('token');
        if ($response->failed() || ! is_string($id) || ! is_string($token)) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not create a sending key.'));
        }

        return ['id' => $id, 'token' => $token];
    }

    public function deleteKey(string $id): void
    {
        $response = $this->api()->delete("/api-keys/{$id}");
        if ($response->failed() && $response->status() !== 404) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not revoke the sending key.'));
        }
    }

    // The Resend id of the domain one of Lifna's own senders lives on, so sites without
    // a verified domain of their own still get a key that can only send as Lifna.
    public function platformDomainId(string $fromAddress): ?string
    {
        $name = strtolower(substr(strrchr($fromAddress, '@') ?: '', 1));
        if ($name === '') {
            return null;
        }

        /** @var string|null $id */
        $id = Cache::remember("lifna.resend.platform_domain_id.{$name}", now()->addHour(), function () use ($name): ?string {
            $response = $this->api()->get('/domains', ['limit' => 100]);
            if ($response->failed()) {
                throw new RuntimeException($this->errorMessage($response->json(), 'Could not list Resend domains.'));
            }

            foreach ((array) $response->json('data', []) as $domain) {
                if (is_array($domain) && is_string($domain['name'] ?? null) && strtolower($domain['name']) === $name && is_string($domain['id'] ?? null)) {
                    return $domain['id'];
                }
            }

            return null;
        });

        return $id;
    }

    /** @return array<string, mixed>|null */
    private function retrieveDomain(string $id): ?array
    {
        $response = $this->api()->get("/domains/{$id}");
        if ($response->status() === 404) {
            return null;
        }
        if ($response->failed()) {
            throw new RuntimeException($this->errorMessage($response->json(), 'Could not retrieve the sending domain.'));
        }

        $data = $response->json();

        return is_array($data) ? $this->stringKeyArray($data) : null;
    }

    /** @param  array<string, mixed>  $data */
    private function persist(SiteSendingDomain $domain, array $data): SiteSendingDomain
    {
        $status = is_scalar($data['status'] ?? null) ? (string) $data['status'] : $domain->status;

        $domain->update([
            'resend_domain_id' => is_scalar($data['id'] ?? null) ? (string) $data['id'] : $domain->resend_domain_id,
            'region' => is_scalar($data['region'] ?? null) ? (string) $data['region'] : $domain->region,
            'status' => $status,
            'dns_records' => array_key_exists('records', $data) ? $this->normalizeRecords($data['records']) : $domain->dns_records,
            'last_checked_at' => now(),
            'verified_at' => $status === 'verified' ? ($domain->verified_at ?? now()) : null,
            'check_error' => null,
        ]);

        return $domain->refresh();
    }

    private function markFailed(SiteSendingDomain $domain, string $message): SiteSendingDomain
    {
        $domain->update([
            'last_checked_at' => now(),
            'check_error' => mb_substr($message, 0, 500),
        ]);

        return $domain->refresh();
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
