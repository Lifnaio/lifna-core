<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LocalAccessTokenService
{
    public const ABILITY_PULL = 'pull';

    public const ABILITY_PUSH = 'push';

    public const ABILITY_LIFECYCLE = 'lifecycle';

    public const ABILITY_READ = 'read';

    public const ABILITY_SHELL = 'shell';

    public const CLI_ABILITIES = [self::ABILITY_READ, self::ABILITY_SHELL, self::ABILITY_PULL];

    public const DEFAULT_DAYS = 90;

    /** @return array{0: LocalAccessToken, 1: string} */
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

    /** The project signed in and may use the environment, so whatever went wrong before is over. */
    public function recordVerified(LocalAccessToken $token): void
    {
        $token->forceFill(['verified_at' => now(), 'failed_at' => null, 'failure_reason' => null])->save();
    }

    public function recordFailure(LocalAccessToken $token, string $reason): void
    {
        $token->forceFill(['failed_at' => now(), 'failure_reason' => $reason])->save();
    }

    /**
     * Why a token was refused, for whoever holds it. Anyone else gets one answer for every reason, so guessing
     * tells them nothing.
     */
    public function refusal(string $plainToken, Site $site, Environment $environment, string $ability): string
    {
        $token = LocalAccessToken::with(['site', 'environment'])->where('token_hash', $this->hash($plainToken))->first();
        if (! $token instanceof LocalAccessToken) {
            return 'Invalid Lifna local access token.';
        }
        if ($token->revoked_at !== null) {
            return 'This access token was revoked. Create a new one in Lifna and connect again.';
        }
        if ($token->expires_at?->isPast() === true) {
            return "This access token expired on {$token->expires_at->format('j M Y')}. Create a new one in Lifna and connect again.";
        }
        if (($token->site_id !== null && $token->site_id !== $site->id) || ($token->environment_id !== null && $token->environment_id !== $environment->id)) {
            $made = $token->site?->slug . ($token->environment instanceof Environment ? "/{$token->environment->slug}" : '');
            $reason = "This access token is for {$made}, not {$site->slug}/{$environment->slug}.";
            $this->recordFailure($token, $reason);

            return $reason;
        }

        return match ($ability) {
            self::ABILITY_PUSH => 'This access token may not push. Allow it under Data and local development in Lifna. Nothing was changed.',
            self::ABILITY_LIFECYCLE => 'This access token may not start or pause the environment. Allow it under Data and local development in Lifna.',
            default => 'This access token may not do that.',
        };
    }

    /**
     * What a project may do changes without a new token, so nobody has to connect again to push once.
     *
     * @param  array<int, string>  $abilities
     */
    public function changeAbilities(LocalAccessToken $token, array $abilities): void
    {
        $token->update(['abilities' => $this->projectAbilities($abilities)]);
    }

    /**
     * A new value with the same name, scope, permissions and length of life. The old one stops working at once.
     *
     * @return array{0: LocalAccessToken, 1: string}
     */
    public function replace(LocalAccessToken $token, User $user): array
    {
        return DB::transaction(function () use ($token, $user): array {
            $days = $token->expires_at !== null && $token->created_at !== null ? max(1, (int) round($token->created_at->diffInDays($token->expires_at))) : self::DEFAULT_DAYS;
            $this->revoke($token);

            return $this->issue($user, $token->site, $token->environment, $token->name, $token->abilities ?? [], now()->addDays($days));
        });
    }

    /**
     * Pull is what lets a project sign in at all, so every project token has it. The rest is added on request.
     *
     * @param  array<int, string>  $abilities
     * @return list<string>
     */
    public function projectAbilities(array $abilities): array
    {
        return array_values(array_intersect([self::ABILITY_PULL, self::ABILITY_PUSH, self::ABILITY_LIFECYCLE], [self::ABILITY_PULL, ...$abilities]));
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
