<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\LocalAccessTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LocalAccessTokenController extends Controller
{
    public function __construct(private readonly LocalAccessTokenService $tokens, private readonly ActionRecorder $recorder) {}

    public function store(Request $request, string $slug): RedirectResponse
    {
        $site = $this->site($slug);
        $user = $this->person($request);

        $validated = $request->validate([
            'environment_id' => ['required', 'exists:environments,id'],
            'name' => ['nullable', 'string', 'max:120'],
            ...$this->abilityRules(),
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $env = Environment::where('site_id', $site->id)->findOrFail((int) $validated['environment_id']);
        [$token, $plainToken] = $this->tokens->issue(
            $user,
            $site,
            $env,
            ($validated['name'] ?? null) ?: "DDEV {$env->slug}",
            $this->tokens->projectAbilities($validated['abilities'] ?? []),
            now()->addDays((int) ($validated['expires_in_days'] ?? LocalAccessTokenService::DEFAULT_DAYS)),
        );
        $this->audit($token, $user, 'Created');

        return $this->showOnce($token, $plainToken, $site, 'Access token created. Copy it now; Lifna only shows it once.');
    }

    /** Whether the project has signed in yet, for the page that waits for it. */
    public function show(Request $request, string $slug, LocalAccessToken $token): JsonResponse
    {
        $this->own($request, $this->site($slug), $token);

        return response()->json(['state' => $token->connectionState()->value])->header('Cache-Control', 'private, no-store');
    }

    /** Changes what a connected project may do, so it doesn't need a second token. */
    public function update(Request $request, string $slug, LocalAccessToken $token): RedirectResponse
    {
        $user = $this->own($request, $this->site($slug), $token);
        abort_unless($token->connectionState()->isUsable(), 409, 'This access token has ended.');
        $validated = $request->validate($this->abilityRules());
        $this->tokens->changeAbilities($token, $validated['abilities'] ?? []);
        $this->audit($token, $user, 'Changed the permissions of');

        return back()->with('success', "Permissions changed. {$token->name} uses them straight away.");
    }

    public function replace(Request $request, string $slug, LocalAccessToken $token): RedirectResponse
    {
        $site = $this->site($slug);
        $user = $this->own($request, $site, $token);
        abort_unless($token->environment instanceof Environment, 409, 'Create a token for this environment instead.');
        [$new, $plainToken] = $this->tokens->replace($token, $user);
        $this->audit($new, $user, 'Replaced');

        return $this->showOnce($new, $plainToken, $site, 'Access token replaced. The old one no longer works.');
    }

    public function destroy(Request $request, string $slug, LocalAccessToken $token): RedirectResponse
    {
        $site = $this->site($slug);
        $user = $this->person($request);

        if ($token->site_id !== null && $token->site_id !== $site->id) {
            abort(404);
        }

        if ($token->site_id === null && $token->user_id !== $user->id && ! $user->isAdmin()) {
            abort(404);
        }

        $this->tokens->revoke($token);
        $this->audit($token, $user, 'Revoked', $site);

        return back()->with('success', 'Access token revoked.');
    }

    /** @return array<string, list<string>> */
    private function abilityRules(): array
    {
        return ['abilities' => ['nullable', 'array'], 'abilities.*' => ['in:pull,push,lifecycle']];
    }

    private function site(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        return $site;
    }

    private function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** A token acts as the person who made it, so only they may widen it or see its new value. */
    private function own(Request $request, Site $site, LocalAccessToken $token): User
    {
        $user = $this->person($request);
        abort_unless($token->site_id === $site->id && $token->user_id === $user->id, 404);

        return $user;
    }

    private function showOnce(LocalAccessToken $token, string $plainToken, Site $site, string $message): RedirectResponse
    {
        return back()->with('local_access_token', [
            'id' => $token->id,
            'plain' => $plainToken,
            'name' => $token->name,
            'site_slug' => $site->slug,
            'environment_slug' => $token->environment?->slug,
            'scope' => "{$site->slug}/{$token->environment?->slug}",
            'abilities' => $token->abilities,
            'expires_at' => $token->expires_at?->format('j F Y'),
        ])->with('success', $message);
    }

    private function audit(LocalAccessToken $token, User $user, string $what, ?Site $site = null): void
    {
        $may = implode(', ', $token->abilities ?? []);
        $message = "{$what} the DDEV access token {$token->name} ({$may})";
        $this->recorder->start('audit', $site ?? $token->site, $token->environment, $user, $message)->succeed($message);
    }
}
