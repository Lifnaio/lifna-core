<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\McpGrant;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use App\Services\PasswordPolicy;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NewPasswordController extends Controller
{
    public function create(Request $request, string $token): View
    {
        return view('auth.reset-password', [
            'email' => $request->query('email'),
            'token' => $token,
        ]);
    }

    public function store(Request $request, PasswordPolicy $passwordPolicy, McpOAuthService $oauth): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => $passwordPolicy->rules(extra: ['confirmed']),
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) use ($oauth): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                // A reset is how someone takes back an account, so access made with the old password goes too.
                $user->localAccessTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $user->mcpGrants()->active()->get()->each(fn (McpGrant $grant) => $oauth->revoke($grant));

                event(new PasswordReset($user));
            },
        );

        if ($status === Password::PASSWORD_RESET) {
            return redirect()->route('login')->with('success', 'Your password has been reset. You can sign in now. Command line, DDEV and AI assistant connections need connecting again.');
        }

        return back()->withErrors([
            'email' => 'This password reset link is invalid or has expired.',
        ])->onlyInput('email');
    }
}
