<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use RuntimeException;

class GitHubAccountLinker
{
    /**
     * @param  array{id: int|string, login: string}  $githubUser
     * @param  array{access_token: string, refresh_token: ?string, expires_at: ?\Illuminate\Support\Carbon}  $tokens
     */
    public function connect(User $user, array $githubUser, array $tokens): void
    {
        $githubId = (string) $githubUser['id'];
        if (User::where('github_id', $githubId)->whereKeyNot($user->getKey())->exists()) {
            throw new RuntimeException('That GitHub account is already connected to another Lifna account. Sign in to that Lifna account or disconnect GitHub there first.');
        }

        $user->update([
            'github_id' => $githubId,
            'github_username' => $githubUser['login'],
            'github_token' => $tokens['access_token'],
            'github_refresh_token' => $tokens['refresh_token'],
            'github_token_expires_at' => $tokens['expires_at'],
            'github_connected_at' => now(),
        ]);
    }
}
