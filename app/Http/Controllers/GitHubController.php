<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\GitHubService;
use App\Services\InteractiveLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

class GitHubController extends Controller
{
    // Connecting from a site's settings returns there, to the repository card.
    private const string SITE_SETTINGS_RETURN = '/^sites\.settings:([a-z0-9\-]+)$/';

    public function __construct(private readonly GitHubService $github) {}

    public function redirect(Request $request)
    {
        $returnTo = $this->returnRoute($this->requestedReturn($request), $request->user());

        if (! $this->github->isConfigured()) {
            return $this->redirectTo($request->user() ? $returnTo : 'login')
                ->with('error', 'GitHub is not configured yet.');
        }

        $state = Str::random(40);
        $request->session()->put('github_oauth_state', $state);
        $request->session()->put('github_oauth_return_to', $returnTo);

        return redirect()->away($this->github->authorizationUrl($state));
    }

    public function callback(Request $request, InteractiveLogin $login)
    {
        $returnTo = $this->returnRoute($request->session()->pull('github_oauth_return_to'), $request->user());
        $errorRoute = $request->user() ? $returnTo : 'login';

        if ($request->filled('error')) {
            return $this->redirectTo($errorRoute)
                ->with('error', 'GitHub connection was cancelled.');
        }

        // Installing the GitHub App lands here without our OAuth state, so the
        // code can't be trusted. Start a normal, state-checked connection
        // instead; GitHub skips the consent screen for an authorised App.
        if ($request->filled('installation_id') && blank($request->input('state'))) {
            return $request->user()
                ? redirect()->route('github.connect', ['return_to' => 'sites.create'])
                : redirect()->route('login')->with('success', 'Lifna is installed on GitHub. Sign in to continue.');
        }

        $expectedState = (string) $request->session()->pull('github_oauth_state');
        if (blank($expectedState) || ! hash_equals($expectedState, (string) $request->input('state'))) {
            return $this->redirectTo($errorRoute)
                ->with('error', 'GitHub connection could not be verified. Please try again.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
        ]);

        try {
            $tokens = $this->github->exchangeCode($validated['code']);
            $githubUser = $this->github->fetchUser($tokens['access_token']);
        } catch (RuntimeException $e) {
            return $this->redirectTo($errorRoute)->with('error', $e->getMessage());
        }

        if ($request->user()) {
            try {
                $this->connectUser($request->user(), $githubUser, $tokens);
            } catch (RuntimeException $e) {
                return $this->redirectTo($returnTo)->with('error', $e->getMessage());
            }

            return $this->redirectTo($returnTo)
                ->with('success', 'GitHub connected.');
        }

        try {
            $user = $this->findOrCreateUser($tokens['access_token'], $githubUser);
        } catch (RuntimeException $e) {
            return redirect()->route('login')->with('error', $e->getMessage());
        }

        if ($user->isBlocked()) {
            return redirect()->route('login')
                ->with('error', 'This account has been blocked. Please contact Lifna support.');
        }

        $this->connectUser($user, $githubUser, $tokens);

        return $login->start($request, $user, options: [
            'redirect_route' => $user->wasRecentlyCreated && app(PlanCatalogue::class)->billingEnabled() ? 'workspace.setup' : $returnTo,
            'success' => $user->wasRecentlyCreated ? 'Lifna account created with GitHub.' : 'Signed in with GitHub.',
        ]);
    }

    public function disconnect(Request $request)
    {
        $request->user()->update([
            'github_id' => null,
            'github_username' => null,
            'github_token' => null,
            'github_refresh_token' => null,
            'github_token_expires_at' => null,
            'github_connected_at' => null,
        ]);

        return redirect()->route('account.show')
            ->with('success', 'GitHub disconnected.');
    }

    private function returnRoute(?string $route, ?User $user = null): string
    {
        $fallback = $user instanceof User ? 'account.show' : 'sites.index';
        $allowed = $user instanceof User
            ? ['account.show', 'sites.create', 'sites.index', 'dashboard']
            : ['sites.index', 'dashboard', 'sites.create', 'login', 'register'];

        if ($user instanceof User && is_string($route) && preg_match(self::SITE_SETTINGS_RETURN, $route) === 1) {
            return $route;
        }

        return in_array($route, $allowed, true) ? $route : $fallback;
    }

    private function requestedReturn(Request $request): ?string
    {
        $route = $request->query('return_to');
        if ($route === 'sites.settings' && is_string($request->query('site'))) {
            return 'sites.settings:' . $request->query('site');
        }

        return is_string($route) ? $route : null;
    }

    private function redirectTo(string $returnTo): RedirectResponse
    {
        if (preg_match(self::SITE_SETTINGS_RETURN, $returnTo, $matches) === 1) {
            return redirect()->to(route('sites.settings', [$matches[1], 'tab' => 'build']) . '#repository');
        }

        return redirect()->route($returnTo);
    }

    /**
     * @param  array{access_token: string, refresh_token: ?string, expires_at: ?\Illuminate\Support\Carbon}  $tokens
     */
    private function connectUser(User $user, array $githubUser, array $tokens): void
    {
        $githubId = (string) $githubUser['id'];
        $existingUser = User::where('github_id', $githubId)
            ->whereKeyNot($user->getKey())
            ->first();

        if ($existingUser) {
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

    private function findOrCreateUser(string $token, array $githubUser): User
    {
        $githubId = (string) $githubUser['id'];
        $user = User::where('github_id', $githubId)->first();

        if ($user) {
            return $user;
        }

        $email = $this->github->fetchVerifiedEmail($token, $githubUser);

        if (blank($email)) {
            throw new RuntimeException('GitHub did not provide an email Lifna can match to your account. Sign in with email and password once, then connect GitHub from your account settings.');
        }

        $user = User::where('email', $email)->first();

        if ($user) {
            return $user;
        }

        $user = User::create([
            'name' => $githubUser['name'] ?? $githubUser['login'],
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make(Str::random(64)),
            'account_type' => 'customer',
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
            'github_id' => $githubId,
            'github_username' => $githubUser['login'],
            'github_token' => $token,
            'github_connected_at' => now(),
        ]);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $user->assignRole('customer');

        return $user;
    }
}
