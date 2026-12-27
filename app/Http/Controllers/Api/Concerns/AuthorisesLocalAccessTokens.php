<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Checks a DDEV or CLI token against one environment. The controller provides $tokens. */
trait AuthorisesLocalAccessTokens
{
    /** @return array{0: Site, 1: Environment, 2: LocalAccessToken, 3: User} */
    private function authorise(Request $request, string $siteSlug, string $envSlug, string $ability): array
    {
        $plainToken = $request->bearerToken();

        if (! $plainToken) {
            abort(401, 'Missing Lifna local access token.');
        }

        $site = Site::where('slug', $siteSlug)->first();
        $env = $site?->environments()->where('slug', $envSlug)->first();
        if (! $site instanceof Site || ! $env instanceof Environment) {
            // Only a working token learns that a site doesn't exist, or anyone could list customers' slugs.
            abort($this->tokens->findValidCliToken($plainToken, $ability) instanceof LocalAccessToken ? 404 : 401, 'Unknown site or environment, or invalid Lifna local access token.');
        }

        $token = $this->tokens->findValidToken($plainToken, $site, $env, $ability);
        if (! $token instanceof LocalAccessToken) {
            abort(401, 'Invalid Lifna local access token.');
        }

        // Pulling copies the site's data out, so it needs the same right as downloading a backup.
        $policy = $ability === LocalAccessTokenService::ABILITY_PULL ? 'update' : 'deploy';
        if (! $token->user instanceof User || $token->user->isBlocked() || Gate::forUser($token->user)->denies($policy, $site)) {
            abort(403);
        }

        return [$site, $env, $token, $token->user];
    }
}
