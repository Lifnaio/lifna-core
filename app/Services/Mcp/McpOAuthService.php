<?php

namespace App\Services\Mcp;

use App\Models\McpClient;
use App\Models\McpGrant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class McpOAuthService
{
    private const int CODE_TTL_MINUTES = 5;

    /**
     * @param  list<string>  $redirectUris
     */
    public function registerClient(string $name, array $redirectUris): McpClient
    {
        if ($redirectUris === [] || count($redirectUris) > 5) {
            throw new InvalidArgumentException('Provide between one and five redirect_uris.');
        }

        foreach ($redirectUris as $uri) {
            if (! $this->isAcceptableRedirectUri($uri)) {
                throw new InvalidArgumentException("Redirect URI not allowed: {$uri}");
            }
        }

        return McpClient::create([
            'client_id' => 'lmc_' . Str::random(32),
            'name' => Str::limit(trim(strip_tags($name)) ?: 'Unnamed AI client', 80, ''),
            'redirect_uris' => array_values(array_unique($redirectUris)),
        ]);
    }

    /**
     * https anywhere, http only on loopback (RFC 8252 native apps), or a private-use
     * scheme for desktop clients. Never schemes a browser would execute or read locally.
     */
    public function isAcceptableRedirectUri(string $uri): bool
    {
        if (strlen($uri) > 2048 || str_contains($uri, '#')) {
            return false;
        }

        $parts = parse_url($uri);
        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme === '') {
            return false;
        }

        if ($scheme === 'https') {
            return ($parts['host'] ?? '') !== '';
        }

        if ($scheme === 'http') {
            return in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true);
        }

        if (in_array($scheme, ['javascript', 'data', 'file', 'vbscript', 'blob', 'about', 'ftp', 'ws', 'wss'], true)) {
            return false;
        }

        return (bool) preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme);
    }

    /**
     * @param  list<string>  $scopes
     * @param  list<int>|null  $siteIds
     */
    public function issueCode(
        User $user,
        McpClient $client,
        string $redirectUri,
        string $codeChallenge,
        array $scopes,
        ?array $siteIds,
        bool $allowProduction,
        ?int $teamId = null,
    ): string {
        if (! $client->allowsRedirect($redirectUri)) {
            throw new InvalidArgumentException('Unknown redirect_uri for this client.');
        }

        $scopes = $this->normaliseScopes($scopes);
        $code = 'lmca_' . Str::random(48);

        // Abandoned consent flows leave unexchanged rows behind; sweep them as we go.
        McpGrant::where('user_id', $user->id)->whereNotNull('code_hash')->where('code_expires_at', '<', now())->delete();

        McpGrant::create([
            'user_id' => $user->id,
            'mcp_client_id' => $client->id,
            'team_id' => $teamId,
            'scopes' => $scopes,
            'site_ids' => $siteIds === null ? null : array_values(array_map(intval(...), $siteIds)),
            // Production writes mean nothing without a write-capable scope.
            'allow_production' => $allowProduction && (in_array(McpGrant::SCOPE_WRITE, $scopes, true) || in_array(McpGrant::SCOPE_EXEC, $scopes, true)),
            'code_hash' => $this->hash($code),
            'code_challenge' => $codeChallenge,
            'redirect_uri' => $redirectUri,
            'code_expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES),
        ]);

        return $code;
    }

    /**
     * @return array<string, mixed>|null Token response, or null when the code is invalid.
     */
    public function exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier): ?array
    {
        return DB::transaction(function () use ($code, $clientId, $redirectUri, $verifier): ?array {
            $grant = McpGrant::with('client')
                ->where('code_hash', $this->hash($code))
                ->lockForUpdate()
                ->first();

            if (! $grant instanceof McpGrant) {
                return null;
            }

            $valid = $grant->revoked_at === null
                && $grant->code_expires_at?->isFuture()
                && $grant->client?->client_id === $clientId
                && hash_equals((string) $grant->redirect_uri, $redirectUri)
                && $this->verifierMatches($verifier, (string) $grant->code_challenge);

            if (! $valid) {
                // A failed exchange burns the code so it can't be retried with guesses.
                $grant->delete();

                return null;
            }

            $grant->forceFill([
                'code_hash' => null,
                'code_challenge' => null,
                'code_expires_at' => null,
                'expires_at' => now()->addDays(config()->integer('lifna.mcp.grant_lifetime_days', 365)),
            ]);

            return $this->rotateTokens($grant);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function refresh(string $refreshToken, string $clientId): ?array
    {
        return DB::transaction(function () use ($refreshToken, $clientId): ?array {
            $hash = $this->hash($refreshToken);
            $grant = McpGrant::with('client')->where('refresh_token_hash', $hash)->lockForUpdate()->first();

            if (! $grant instanceof McpGrant) {
                // Replay of an already-rotated refresh token means it leaked: kill the grant.
                $replayed = McpGrant::where('previous_refresh_token_hash', $hash)->first();
                if ($replayed instanceof McpGrant) {
                    $this->revoke($replayed);
                }

                return null;
            }

            if ($grant->revoked_at !== null || $grant->hasExpired() || ! $grant->refresh_expires_at?->isFuture() || $grant->client?->client_id !== $clientId) {
                return null;
            }

            $grant->forceFill(['previous_refresh_token_hash' => $hash]);

            return $this->rotateTokens($grant);
        });
    }

    public function findGrantForAccessToken(string $accessToken): ?McpGrant
    {
        $grant = McpGrant::with(['user', 'client'])
            ->where('access_token_hash', $this->hash($accessToken))
            ->first();

        if (! $grant instanceof McpGrant || $grant->revoked_at !== null || $grant->hasExpired() || ! $grant->access_expires_at?->isFuture()) {
            return null;
        }

        if (! $grant->last_used_at || $grant->last_used_at->lt(now()->subMinute())) {
            $grant->forceFill(['last_used_at' => now()])->save();
        }

        return $grant;
    }

    public function revoke(McpGrant $grant): void
    {
        $grant->forceFill([
            'revoked_at' => now(),
            'access_token_hash' => null,
            'refresh_token_hash' => null,
        ])->save();
    }

    /**
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public function normaliseScopes(array $scopes): array
    {
        $scopes = array_values(array_intersect(McpGrant::SCOPES, $scopes));
        if (! in_array(McpGrant::SCOPE_READ, $scopes, true)) {
            array_unshift($scopes, McpGrant::SCOPE_READ);
        }

        return $scopes;
    }

    /**
     * @return array<string, mixed>
     */
    private function rotateTokens(McpGrant $grant): array
    {
        $access = 'lmcp_' . Str::random(64);
        $refresh = 'lmcr_' . Str::random(64);
        $ttlMinutes = max(5, config()->integer('lifna.mcp.access_token_ttl_minutes', 60));

        $accessExpires = now()->addMinutes($ttlMinutes);
        $refreshExpires = now()->addDays(max(1, config()->integer('lifna.mcp.refresh_token_ttl_days', 30)));
        if ($grant->expires_at !== null) {
            $accessExpires = $accessExpires->min($grant->expires_at);
            $refreshExpires = $refreshExpires->min($grant->expires_at);
        }

        $grant->forceFill([
            'access_token_hash' => $this->hash($access),
            'access_expires_at' => $accessExpires,
            'refresh_token_hash' => $this->hash($refresh),
            'refresh_expires_at' => $refreshExpires,
        ])->save();

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => max(0, (int) round(now()->diffInSeconds($accessExpires))),
            'refresh_token' => $refresh,
            'scope' => implode(' ', $grant->scopes),
        ];
    }

    private function verifierMatches(string $verifier, string $challenge): bool
    {
        // RFC 7636: 43–128 chars from the unreserved set. Only S256 is accepted.
        if ($challenge === '' || ! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    private function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
