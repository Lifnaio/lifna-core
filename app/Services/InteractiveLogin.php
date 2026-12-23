<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs a person in from the login form or GitHub, stopping at the two-factor
 * challenge first when their account has it turned on.
 *
 * @phpstan-type LoginOptions array{password_compromised?: bool, redirect_route?: string|null, success?: string|null}
 */
class InteractiveLogin
{
    private const string PENDING_KEY = 'two_factor_login';

    private const int PENDING_MINUTES = 5;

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
            'options' => $options,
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

        return $this->signIn($request, $user, is_array($pending) && ($pending['remember'] ?? false) === true, [
            'password_compromised' => ($options['password_compromised'] ?? false) === true,
            'redirect_route' => is_string($options['redirect_route'] ?? null) ? $options['redirect_route'] : null,
            'success' => is_string($options['success'] ?? null) ? $options['success'] : null,
        ]);
    }

    /** @param LoginOptions $options */
    private function signIn(Request $request, User $user, bool $remember, array $options): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();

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
