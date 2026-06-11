<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GitHubService
{
    private const AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';

    private const TOKEN_URL = 'https://github.com/login/oauth/access_token';

    private const API_URL = 'https://api.github.com';

    public function isConfigured(): bool
    {
        return filled(config('lifna.github.client_id')) && filled(config('lifna.github.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => config('lifna.github.client_id'),
            'redirect_uri' => $this->redirectUrl(),
            'scope' => config('lifna.github.scope'),
            'state' => $state,
        ]);
    }

    public function exchangeCode(string $code): string
    {
        $response = Http::asForm()
            ->acceptJson()
            ->post(self::TOKEN_URL, [
                'client_id' => config('lifna.github.client_id'),
                'client_secret' => config('lifna.github.client_secret'),
                'redirect_uri' => $this->redirectUrl(),
                'code' => $code,
            ]);

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new RuntimeException('GitHub did not return an access token.');
        }

        return $response->json('access_token');
    }

    public function fetchUser(string $token): array
    {
        $response = $this->api($token)->get(self::API_URL . '/user');

        if (! $response->successful()) {
            throw new RuntimeException('Could not read your GitHub account.');
        }

        return $response->json();
    }

    public function fetchPrimaryVerifiedEmail(string $token, array $githubUser): ?string
    {
        if (filled($githubUser['email'] ?? null)) {
            return $githubUser['email'];
        }

        $response = $this->api($token)->get(self::API_URL . '/user/emails');

        if (! $response->successful()) {
            return null;
        }

        $email = collect($response->json())
            ->first(fn ($email) => ($email['primary'] ?? false) && ($email['verified'] ?? false))['email'] ?? null;

        return $email ?: null;
    }

    public function repositories(User $user): array
    {
        $response = $this->api($this->connectedToken($user))
            ->get(self::API_URL . '/user/repos', [
                'affiliation' => 'owner,collaborator,organization_member',
                'per_page' => 100,
                'sort' => 'updated',
                'direction' => 'desc',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Could not read your GitHub repositories.');
        }

        return collect($response->json())
            ->filter(fn ($repo) => is_array($repo) && filled($repo['full_name'] ?? null))
            ->map(fn ($repo) => $this->normaliseRepository($repo))
            ->values()
            ->all();
    }

    public function repository(User $user, string $fullName): array
    {
        $response = $this->api($this->connectedToken($user))
            ->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName));

        if (! $response->successful() || blank($response->json('full_name'))) {
            throw new RuntimeException('Could not read that GitHub repository.');
        }

        return $this->normaliseRepository($response->json());
    }

    private function redirectUrl(): string
    {
        return config('lifna.github.redirect_url') ?: route('github.callback');
    }

    private function api(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->withHeaders([
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => config('app.name', 'Lifna'),
            ]);
    }

    private function connectedToken(User $user): string
    {
        $token = $user->getGithubTokenDecrypted();

        if (! $token) {
            throw new RuntimeException('Connect GitHub before choosing a repository.');
        }

        return $token;
    }

    private function normaliseRepository(array $repo): array
    {
        $fullName = $repo['full_name'];

        return [
            'full_name' => $fullName,
            'clone_url' => $repo['clone_url'] ?? "https://github.com/{$fullName}.git",
            'default_branch' => $repo['default_branch'] ?? 'main',
            'private' => (bool) ($repo['private'] ?? false),
            'pushed_at' => $repo['pushed_at'] ?? null,
        ];
    }

    private function encodeRepositoryFullName(string $fullName): string
    {
        return collect(explode('/', $fullName))
            ->map(fn ($part) => rawurlencode($part))
            ->implode('/');
    }
}
