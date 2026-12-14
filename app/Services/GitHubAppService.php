<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Lifna's GitHub App: mints one-hour installation tokens limited to a single
 * repository, so a leaked token can't reach a customer's other repositories.
 */
class GitHubAppService
{
    private const string API_URL = 'https://api.github.com';

    /** Only what security updates, deploys and the git mirror need. */
    private const array PERMISSIONS = [
        'contents' => 'write',
        'pull_requests' => 'write',
        'checks' => 'read',
        'statuses' => 'read',
    ];

    /** Builds only ever read code, so their token cannot push even if a build script steals it. */
    private const array READ_ONLY_PERMISSIONS = ['contents' => 'read'];

    public function isConfigured(): bool
    {
        return filled(config('lifna.github.app_id')) && $this->privateKey() !== null;
    }

    public function installUrl(): ?string
    {
        $slug = config('lifna.github.app_slug');

        return is_string($slug) && $slug !== '' ? 'https://github.com/apps/' . rawurlencode($slug) . '/installations/new' : null;
    }

    /**
     * Returns null when the App isn't installed on the repository (or Lifna
     * can't see it), so callers can fall back to the legacy OAuth token.
     */
    public function installationIdFor(string $fullName): ?int
    {
        $response = Http::withToken($this->jwt())
            ->acceptJson()
            ->withHeaders($this->headers())
            ->get(self::API_URL . '/repos/' . $this->encode($fullName) . '/installation');

        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw new RuntimeException('GitHub App installation lookup failed (HTTP ' . $response->status() . ').');
        }

        $id = $response->json('id');

        return is_int($id) ? $id : null;
    }

    public function repositoryToken(int $installationId, string $fullName, bool $readOnly = false): string
    {
        return $this->mintToken($installationId, $fullName, $readOnly ? self::READ_ONLY_PERMISSIONS : self::PERMISSIONS, $readOnly ? ':read' : '');
    }

    /**
     * A token with only $permissions, for features that need a permission the
     * main token doesn't ask for. GitHub refuses the whole request if the App
     * was never granted one of them, so the main token can't carry it.
     *
     * @param  array<string, string>  $permissions
     */
    public function scopedToken(int $installationId, string $fullName, array $permissions): string
    {
        ksort($permissions);

        return $this->mintToken($installationId, $fullName, $permissions, ':' . md5((string) json_encode($permissions)));
    }

    /** @param  array<string, string>  $permissions */
    private function mintToken(int $installationId, string $fullName, array $permissions, string $cacheSuffix): string
    {
        $cacheKey = 'lifna:github-app-token:' . $installationId . ':' . strtolower($fullName) . $cacheSuffix;
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                Cache::forget($cacheKey);
            }
        }

        $repository = explode('/', $fullName, 2)[1] ?? $fullName;
        $response = Http::withToken($this->jwt())
            ->acceptJson()
            ->withHeaders($this->headers())
            ->post(self::API_URL . '/app/installations/' . $installationId . '/access_tokens', [
                'repositories' => [$repository],
                'permissions' => $permissions,
            ]);

        $token = $response->json('token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('GitHub App token request failed (HTTP ' . $response->status() . ').');
        }

        // Tokens last an hour; stop reusing them well before that so a long
        // deploy or push never starts with one about to expire.
        Cache::put($cacheKey, Crypt::encryptString($token), now()->addMinutes(45));

        return $token;
    }

    private function jwt(): string
    {
        $key = $this->privateKey();
        if ($key === null) {
            throw new RuntimeException('The GitHub App private key is not configured.');
        }

        $now = now()->getTimestamp();
        $segments = [
            $this->base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            // GitHub allows up to 10 minutes; backdating covers clock drift.
            $this->base64Url((string) json_encode(['iat' => $now - 60, 'exp' => $now + 540, 'iss' => config()->string('lifna.github.app_id')])),
        ];

        $signature = '';
        if (! openssl_sign(implode('.', $segments), $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Could not sign the GitHub App token request.');
        }
        $segments[] = $this->base64Url($signature);

        return implode('.', $segments);
    }

    private function privateKey(): ?string
    {
        // Hosts with an ephemeral filesystem (Laravel Cloud) can't hold the PEM file, so it can come from the environment.
        $encoded = config('lifna.github.app_private_key_base64');
        if (is_string($encoded) && $encoded !== '') {
            $key = base64_decode($encoded, true);

            return is_string($key) && $key !== '' ? $key : null;
        }

        $path = config('lifna.github.app_private_key_path');
        if (! is_string($path) || $path === '') {
            return null;
        }

        $path = str_starts_with($path, '/') ? $path : base_path($path);
        if (! is_readable($path)) {
            return null;
        }

        $key = file_get_contents($path);

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'X-GitHub-Api-Version' => '2022-11-28',
            'User-Agent' => config()->string('app.name', 'Lifna'),
        ];
    }

    private function encode(string $fullName): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $fullName)));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
