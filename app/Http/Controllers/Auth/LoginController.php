<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\CompromisedPasswordChecker;
use App\Services\InteractiveLogin;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController extends Controller
{
    public function showForm(): View
    {
        return view('auth.login');
    }

    public function login(Request $request, CompromisedPasswordChecker $passwordChecker, InteractiveLogin $login)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        // validate() rather than attempt() so nobody is signed in before the two-factor step.
        if (! Auth::validate($credentials)) {
            return back()->withErrors([
                'email' => 'The provided credentials do not match our records.',
            ])->onlyInput('email');
        }

        $user = Auth::getLastAttempted();
        abort_unless($user instanceof User, 500);

        if ($user->isBlocked()) {
            return back()->withErrors([
                'email' => 'This account has been blocked. Please contact Lifna support.',
            ])->onlyInput('email');
        }

        return $login->start($request, $user, $request->boolean('remember'), [
            'password_compromised' => $passwordChecker->isCompromised($credentials['password']),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('welcome');
    }
}
