<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Signs a person in from the login form or GitHub, stopping at the two-factor
 * challenge first when their account has it turned on.
 *
 * @phpstan-type GitHubLink array{user: array{id: int|string, login: string}, tokens: array{access_token: string, refresh_token: ?string, expires_at: ?\Illuminate\Support\Carbon}}
 * @phpstan-type LoginOptions array{password_compromised?: bool, redirect_route?: string|null, success?: string|null, github?: GitHubLink|null}
 */
class InteractiveLogin
{
    private const string PENDING_KEY = 'two_factor_login';

    private const int PENDING_MINUTES = 5;

    public function __construct(private readonly GitHubAccountLinker $github) {}

    /** @param LoginOptions $options */
    public function start(Request $request, User $user, bool $remember = false, array $options = []): RedirectResponse
    {
        if (! $user->hasTwoFactorEnabled()) {
            return $this->signIn($request, $user, $remember, $options);
        }

        $request->session()->put(self::PENDING_KEY, [
            'user_id' => $user->id,
            'remember' => $remember,
            'expires_at' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp(),
            'options' => Arr::except($options, 'github'),
            // Encrypted because sessions can be stored unencrypted, and this holds a GitHub token.
            'github' => isset($options['github']) ? Crypt::encrypt($options['github']) : null,
        ]);

        return redirect()->route('two-factor.challenge');
    }

    public function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING_KEY);
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING_KEY);

            return null;
        }

        $user = User::find($pending['user_id'] ?? null);

        return $user instanceof User && ! $user->isBlocked() && $user->hasTwoFactorEnabled() ? $user : null;
    }

    public function completeChallenge(Request $request, User $user): RedirectResponse
    {
        $pending = $request->session()->pull(self::PENDING_KEY);
        $options = is_array($pending) && is_array($pending['options'] ?? null) ? $pending['options'] : [];
        /** @var GitHubLink|null $github */
        $github = is_array($pending) && is_string($pending['github'] ?? null) ? Crypt::decrypt($pending['github']) : null;

        return $this->signIn($request, $user, is_array($pending) && ($pending['remember'] ?? false) === true, [
            'password_compromised' => ($options['password_compromised'] ?? false) === true,
            'redirect_route' => is_string($options['redirect_route'] ?? null) ? $options['redirect_route'] : null,
            'success' => is_string($options['success'] ?? null) ? $options['success'] : null,
            'github' => $github,
        ]);
    }

    /** @param LoginOptions $options */
    private function signIn(Request $request, User $user, bool $remember, array $options): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();

        // Only now, so a GitHub token never reaches an account whose two-factor step wasn't passed.
        if (isset($options['github'])) {
            try {
                $this->github->connect($user, $options['github']['user'], $options['github']['tokens']);
            } catch (RuntimeException $e) {
                return redirect()->route('account.show')->with('error', $e->getMessage());
            }
        }

        if ($options['password_compromised'] ?? false) {
            $request->session()->put('password_change_required', true);
            $request->session()->put('password_change_required_reason', 'compromised');
            $request->session()->put('password_change_required_at', now()->toIso8601String());

            return redirect()->route('account.password.required');
        }

        if ($route = $options['redirect_route'] ?? null) {
            $response = redirect()->route($route);

            return ($options['success'] ?? null) ? $response->with('success', $options['success']) : $response;
        }

        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        return redirect()->intended(route('sites.index'));
    }
}
