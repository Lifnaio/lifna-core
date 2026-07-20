<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\GitHubService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Role;

class GitHubController extends Controller
{
    public function __construct(private readonly GitHubService $github) {}

    public function redirect(Request $request)
    {
        $returnTo = $this->returnRoute($request->query('return_to'), $request->user());

        if (! $this->github->isConfigured()) {
            return redirect()->route($request->user() ? $returnTo : 'login')
                ->with('error', 'GitHub is not configured yet.');
        }

        $state = Str::random(40);
        $request->session()->put('github_oauth_state', $state);
        $request->session()->put('github_oauth_return_to', $returnTo);

        return redirect()->away($this->github->authorizationUrl($state));
    }

    public function callback(Request $request)
    {
        $returnTo = $this->returnRoute($request->session()->pull('github_oauth_return_to'), $request->user());
        $errorRoute = $request->user() ? $returnTo : 'login';

        if ($request->filled('error')) {
            return redirect()->route($errorRoute)
                ->with('error', 'GitHub connection was cancelled.');
        }

        $expectedState = (string) $request->session()->pull('github_oauth_state');
        if (blank($expectedState) || ! hash_equals($expectedState, (string) $request->input('state'))) {
            return redirect()->route($errorRoute)
                ->with('error', 'GitHub connection could not be verified. Please try again.');
        }

        $validated = $request->validate([
            'code' => ['required', 'string'],
        ]);

        try {
            $token = $this->github->exchangeCode($validated['code']);
            $githubUser = $this->github->fetchUser($token);
        } catch (RuntimeException $e) {
            return redirect()->route($errorRoute)->with('error', $e->getMessage());
        }

        if ($request->user()) {
            try {
                $this->connectUser($request->user(), $githubUser, $token);
            } catch (RuntimeException $e) {
                return redirect()->route($returnTo)->with('error', $e->getMessage());
            }

            return redirect()->route($returnTo)
                ->with('success', 'GitHub connected.');
        }

        try {
            $user = $this->findOrCreateUser($token, $githubUser);
        } catch (RuntimeException $e) {
            return redirect()->route('login')->with('error', $e->getMessage());
        }

        if ($user->isBlocked()) {
            return redirect()->route('login')
                ->with('error', 'This account has been blocked. Please contact Lifna support.');
        }

        $this->connectUser($user, $githubUser, $token);

        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route($returnTo)
            ->with('success', $user->wasRecentlyCreated ? 'Lifna account created with GitHub.' : 'Signed in with GitHub.');
    }

    public function disconnect(Request $request)
    {
        $request->user()->update([
            'github_id' => null,
            'github_username' => null,
            'github_token' => null,
            'github_connected_at' => null,
        ]);

        return redirect()->route('account.show')
            ->with('success', 'GitHub disconnected.');
    }

    private function returnRoute(?string $route, ?User $user = null): string
    {
        $fallback = $user instanceof User ? 'account.show' : 'dashboard';
        $allowed = $user instanceof User
            ? ['account.show', 'sites.create', 'dashboard']
            : ['dashboard', 'sites.create', 'login', 'register'];

        return in_array($route, $allowed, true) ? $route : $fallback;
    }

    private function connectUser(User $user, array $githubUser, string $token): void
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
            'github_token' => $token,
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
