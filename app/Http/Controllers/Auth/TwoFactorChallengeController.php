<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\InteractiveLogin;
use App\Services\TwoFactorAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TwoFactorChallengeController extends Controller
{
    public function __construct(
        private readonly InteractiveLogin $login,
        private readonly TwoFactorAuthentication $twoFactor,
    ) {}

    public function show(Request $request): View|RedirectResponse
    {
        if (! $this->login->pendingUser($request) instanceof User) {
            return redirect()->route('login')->with('error', 'Your sign-in timed out. Please sign in again.');
        }

        return view('auth.two-factor-challenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->login->pendingUser($request);
        if (! $user instanceof User) {
            return redirect()->route('login')->with('error', 'Your sign-in timed out. Please sign in again.');
        }

        $validated = $request->validate([
            'code' => ['nullable', 'string', 'max:20', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:40'],
        ]);

        if (filled($validated['recovery_code'] ?? null)) {
            if (! $this->twoFactor->useRecoveryCode($user, $validated['recovery_code'])) {
                return back()->withErrors(['recovery_code' => 'That recovery code is not valid or has already been used.']);
            }

            return $this->login->completeChallenge($request, $user)
                ->with('warning', 'You signed in with a recovery code. You have ' . count($user->fresh()?->getTwoFactorRecoveryCodesDecrypted() ?? []) . ' left.');
        }

        if (! $this->twoFactor->verify($user, (string) $validated['code'])) {
            return back()->withErrors(['code' => 'That code is not valid. Check your authenticator app and try again.']);
        }

        return $this->login->completeChallenge($request, $user);
    }
}
