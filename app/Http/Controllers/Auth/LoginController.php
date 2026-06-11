<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\CompromisedPasswordChecker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    public function showForm()
    {
        return view('auth.login');
    }

    public function login(Request $request, CompromisedPasswordChecker $passwordChecker)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            if (Auth::user()->isBlocked()) {
                Auth::logout();

                return back()->withErrors([
                    'email' => 'This account has been blocked. Please contact Lifna support.',
                ])->onlyInput('email');
            }

            $request->session()->regenerate();

            $user = Auth::user();
            if ($passwordChecker->isCompromised($credentials['password'])) {
                $request->session()->put('password_change_required', true);
                $request->session()->put('password_change_required_reason', 'compromised');
                $request->session()->put('password_change_required_at', now()->toIso8601String());

                return redirect()->route('account.password.required');
            }

            if ($user->isAdmin()) {
                return redirect()->route('admin.dashboard');
            }

            return redirect()->intended(route('dashboard'));
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('welcome');
    }
}
