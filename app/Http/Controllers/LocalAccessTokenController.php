<?php

namespace App\Http\Controllers;

use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Services\LocalAccessTokenService;
use Illuminate\Http\Request;

class LocalAccessTokenController extends Controller
{
    public function __construct(private readonly LocalAccessTokenService $tokens) {}

    public function store(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $validated = $request->validate([
            'environment_id' => ['nullable', 'exists:environments,id'],
            'name' => ['nullable', 'string', 'max:120'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['in:pull,push,lifecycle'],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $env = empty($validated['environment_id'])
            ? null
            : $site->environments()->findOrFail($validated['environment_id']);
        $expiresAt = now()->addDays((int) ($validated['expires_in_days'] ?? 90));

        [$token, $plainToken] = $this->tokens->issue(
            $request->user(),
            $env ? $site : null,
            $env,
            $validated['name'] ?: ($env ? "DDEV {$env->slug}" : 'DDEV account'),
            $validated['abilities'],
            $expiresAt,
        );

        $targetEnvironmentSlug = $env?->slug
            ?? $site->environments()->where('slug', 'main')->value('slug')
            ?? $site->environments()->value('slug')
            ?? 'main';

        return back()->with('local_access_token', [
            'plain' => $plainToken,
            'name' => $token->name,
            'site_slug' => $site->slug,
            'environment_slug' => $targetEnvironmentSlug,
            'scope' => $env ? "{$site->slug}/{$env->slug}" : 'Account-wide',
            'abilities' => $token->abilities,
            'expires_at' => $token->expires_at?->toDayDateTimeString(),
        ])->with('success', 'Local access token created. Copy it now; Lifna only shows it once.');
    }

    public function destroy(string $slug, LocalAccessToken $token)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        if ($token->site_id !== null && $token->site_id !== $site->id) {
            abort(404);
        }

        if ($token->site_id === null && $token->user_id !== auth()->id() && ! auth()->user()->isAdmin()) {
            abort(404);
        }

        $this->tokens->revoke($token);

        return back()->with('success', 'Local access token revoked.');
    }
}
