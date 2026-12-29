<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\LocalConnectionState;
use App\Models\Action;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The local DDEV projects that can reach one environment. Lifna only knows what a project's token has done here:
 * it can't see whether DDEV is running on someone's computer, and nothing here says that it is.
 */
class DdevConnections
{
    // Long enough to see why a project stopped working, without listing every token ever made.
    private const int ENDED_DAYS = 30;

    public function __construct(private readonly LocalAccessTokenService $tokens) {}

    /** @return Collection<int, LocalAccessToken> working ones first, then those that ended lately */
    public function for(Site $site, Environment $environment): Collection
    {
        $since = now()->subDays(self::ENDED_DAYS);

        return LocalAccessToken::query()->where('site_id', $site->id)
            ->where(fn ($query) => $query->whereNull('environment_id')->orWhere('environment_id', $environment->id))
            ->where(fn ($query) => $query->whereNull('revoked_at')->orWhere('revoked_at', '>', $since))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $since))
            ->with(['user', 'environment'])->latest('id')->get()
            ->sortBy(fn (LocalAccessToken $token): int => $token->connectionState()->isUsable() ? 0 : 1)->values();
    }

    /**
     * The person's own project to show first: the one that connected last, or one still being set up.
     *
     * @param  Collection<int, LocalAccessToken>  $connections
     */
    public function current(Collection $connections, User $user): ?LocalAccessToken
    {
        $order = [LocalConnectionState::Verified, LocalConnectionState::Failed, LocalConnectionState::Unverified];

        return $connections->where('user_id', $user->id)
            ->filter(fn (LocalAccessToken $token): bool => $token->connectionState()->isUsable())
            ->sortBy([
                fn (LocalAccessToken $a, LocalAccessToken $b): int => array_search($a->connectionState(), $order, true) <=> array_search($b->connectionState(), $order, true),
                fn (LocalAccessToken $a, LocalAccessToken $b): int => $b->last_used_at <=> $a->last_used_at,
            ])->first();
    }

    /** Whether one of this person's projects has signed in and may send data here. */
    public function canPush(Site $site, Environment $environment, User $user): bool
    {
        return $this->for($site, $environment)->where('user_id', $user->id)->contains(
            fn (LocalAccessToken $token): bool => $token->connectionState() === LocalConnectionState::Verified && $token->allows(LocalAccessTokenService::ABILITY_PUSH),
        );
    }

    /** The last copy this project finished, in one direction. */
    public function lastTransfer(LocalAccessToken $token, string $direction): ?Action
    {
        $older = $direction === 'push' ? ['push_database', 'push_files'] : ['pull_database', 'pull_files'];

        return Action::query()->where('site_id', $token->site_id)->where('status', 'success')
            ->where('metadata->local_access_token_id', $token->id)
            ->where(fn ($query) => $query->where('type', "data_{$direction}")->orWhereIn('metadata->ddev_action', $older))
            ->latest('id')->first();
    }

    /** What to do next with this project, in a few words. */
    public function nextStep(LocalAccessToken $token, Environment $environment): string
    {
        return match ($token->connectionState()) {
            LocalConnectionState::Unverified => 'Run ddev lifna status in your project, so Lifna can check the connection.',
            LocalConnectionState::Failed => 'Fix the problem above, then run ddev lifna status.',
            LocalConnectionState::Expired, LocalConnectionState::Revoked => 'Replace the token and connect again.',
            LocalConnectionState::Verified => match (true) {
                $environment->status === 'paused' => 'Start the environment before you copy anything.',
                $token->expires_at?->isBefore(now()->addDays(7)) === true => 'Replace the token before it expires.',
                $this->lastTransfer($token, 'pull') instanceof Action => 'Pull again whenever you want fresh data.',
                default => 'Pull the database and files.',
            },
        };
    }

    /** @return array<string, string> what goes wrong, and what to do about it */
    public function troubleshooting(string $name): array
    {
        return [
            'DDEV says "lifna" is not a provider or command' => 'The add-on is missing from this project. Run ddev add-on get lifnaio/ddev-lifna, then ddev restart.',
            'The token is invalid, expired or revoked' => 'Replace it under Projects with access, then run the connect command again.',
            'The token is for another environment' => "Each token works with one environment. Choose the right one at the top of this page, create a token there and connect again. This page is about {$name}.",
            'The token may not push, start or pause' => 'Turn that on with Permissions under Projects with access. The project keeps its token.',
            "{$name} is paused or not running" => 'Run ddev lifna spinup if the token may start it, or start it in Lifna. Then try again.',
            'The upload or download stopped part-way' => 'Run the same command again. An upload of the same data carries on where it stopped, and the site is only changed once all of it has arrived.',
            'The database import fails locally' => 'Your DDEV project may run an older database than Lifna. Compare the versions on this page.',
            'Images are missing after a pull' => 'Only public files are copied. Private files never leave Lifna, so ask support if you need them.',
        ];
    }

    /** @return list<string> what the project may do, in words */
    public function permissions(LocalAccessToken $token): array
    {
        $words = [
            LocalAccessTokenService::ABILITY_PULL => 'Pull',
            LocalAccessTokenService::ABILITY_PUSH => 'Push',
            LocalAccessTokenService::ABILITY_LIFECYCLE => 'Start and pause',
        ];

        return array_values(array_intersect_key($words, array_flip($this->tokens->projectAbilities($token->abilities ?? []))));
    }
}
