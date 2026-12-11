<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

class LocalAccessTokenService
{
    public const ABILITY_PULL = 'pull';

    public const ABILITY_PUSH = 'push';

    public const ABILITY_LIFECYCLE = 'lifecycle';

    public const ABILITY_READ = 'read';

    public const ABILITY_SHELL = 'shell';

    public const CLI_ABILITIES = [self::ABILITY_READ, self::ABILITY_SHELL, self::ABILITY_PULL];

    public function issue(
        User $user,
        ?Site $site,
        ?Environment $environment,
        string $name,
        array $abilities,
        ?CarbonInterface $expiresAt = null,
    ): array {
        $abilities = $this->normaliseAbilities($abilities);
        if ($abilities === []) {
            throw new \InvalidArgumentException('Local access tokens require at least one allowed ability.');
        }
        $plainToken = 'lft_' . Str::random(64);

        $token = LocalAccessToken::create([
            'user_id' => $user->id,
            'site_id' => $site?->id,
            'environment_id' => $environment?->id,
            'name' => $name,
            'token_hash' => $this->hash($plainToken),
            'abilities' => $abilities,
            'expires_at' => $expiresAt,
        ]);

        return [$token, $plainToken];
    }

    public function findValidToken(string $plainToken, Site $site, Environment $environment, string $ability): ?LocalAccessToken
    {
        $token = LocalAccessToken::with('user')
            ->where('token_hash', $this->hash($plainToken))
            ->first();

        if (! $token?->allows($ability)) {
            return null;
        }

        if ($token->site_id !== null && $token->site_id !== $site->id) {
            return null;
        }

        if ($token->environment_id !== null && $token->environment_id !== $environment->id) {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $token;
    }

    public function findValidCliToken(string $plainToken, string $ability): ?LocalAccessToken
    {
        $token = LocalAccessToken::with('user')
            ->where('token_hash', $this->hash($plainToken))
            ->first();

        if (! $token?->allows($ability) || ! $token->user instanceof User) {
            return null;
        }

        $token->forceFill(['last_used_at' => now()])->save();

        return $token;
    }

    public function revoke(LocalAccessToken $token): void
    {
        $token->forceFill(['revoked_at' => now()])->save();
    }

    private function normaliseAbilities(array $abilities): array
    {
        $allowed = [
            self::ABILITY_PULL,
            self::ABILITY_PUSH,
            self::ABILITY_LIFECYCLE,
            self::ABILITY_READ,
            self::ABILITY_SHELL,
        ];

        return array_values(array_intersect($allowed, array_unique($abilities)));
    }

    private function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }
}
