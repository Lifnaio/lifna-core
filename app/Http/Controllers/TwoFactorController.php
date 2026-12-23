<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactorAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TwoFactorController extends Controller
{
    private const string SETUP_SECRET_KEY = 'two_factor_setup_secret';

    public function __construct(private readonly TwoFactorAuthentication $twoFactor) {}

    public function setup(Request $request): View|RedirectResponse
    {
        $user = $this->user($request);
        if ($user->hasTwoFactorEnabled()) {
            return redirect()->route('account.show');
        }

        $secret = $request->session()->get(self::SETUP_SECRET_KEY);
        if (! is_string($secret)) {
            $secret = $this->twoFactor->generateSecret();
            $request->session()->put(self::SETUP_SECRET_KEY, $secret);
        }

        return view('account.two-factor-setup', [
            'qrCode' => $this->twoFactor->qrCodeSvg($user, $secret),
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'required' => $this->twoFactor->isRequired(),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $validated = $request->validate(['code' => ['required', 'string', 'max:20']]);

        $secret = $request->session()->get(self::SETUP_SECRET_KEY);
        if (! is_string($secret)) {
            return redirect()->route('account.two-factor.setup');
        }

        if (! $this->twoFactor->verifyCode($secret, $validated['code'], $user)) {
            return back()->withErrors(['code' => 'That code is not valid. Check the time on your phone is set automatically and try the newest code.']);
        }

        $codes = $this->twoFactor->enable($user, $secret);
        $request->session()->forget(self::SETUP_SECRET_KEY);

        return redirect()->route('account.two-factor.recovery-codes')
            ->with('two_factor_recovery_codes', $codes)
            ->with('success', 'Two-factor authentication is on.');
    }

    public function recoveryCodes(Request $request): View|RedirectResponse
    {
        $codes = $request->session()->get('two_factor_recovery_codes');
        if (! is_array($codes) || $codes === []) {
            return redirect()->route('account.show');
        }

        return view('account.two-factor-recovery-codes', ['codes' => $codes]);
    }

    public function continue(): RedirectResponse
    {
        return redirect()->intended(route('sites.index'));
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $request->validate(['current_password' => ['required', 'current_password']]);
        abort_unless($user->hasTwoFactorEnabled(), 404);

        return redirect()->route('account.two-factor.recovery-codes')
            ->with('two_factor_recovery_codes', $this->twoFactor->regenerateRecoveryCodes($user))
            ->with('success', 'New recovery codes created. The old ones no longer work.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $this->user($request);
        $request->validate(['current_password' => ['required', 'current_password']]);

        $this->twoFactor->disable($user);

        if ($this->twoFactor->isRequired()) {
            return redirect()->route('account.two-factor.setup')
                ->with('success', 'Your old authenticator was removed. Scan the new code to finish.');
        }

        return redirect()->route('account.show')->with('success', 'Two-factor authentication is off.');
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
