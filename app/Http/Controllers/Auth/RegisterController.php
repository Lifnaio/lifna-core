<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Workspaces\SetupController;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\CurrentTeam;
use App\Services\EmailSignupService;
use App\Services\PasswordPolicy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class RegisterController extends Controller
{
    public function __construct(private readonly EmailSignupService $signup, private readonly PlanCatalogue $plans) {}

    public function showForm(Request $request): View
    {
        return view('auth.register', ['preferences' => SetupController::preferences($request)]);
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'terms_accepted' => ['accepted'],
        ], ['terms_accepted.accepted' => 'Tick the box to agree to the terms.']);

        $this->signup->sendLink($validated['name'], $validated['email'], SetupController::preferences($request));

        return redirect()->route('register.sent')->with('signup_email', strtolower(trim((string) $validated['email'])));
    }

    public function sent(): View
    {
        return view('auth.register-sent', ['email' => session('signup_email')]);
    }

    public function showComplete(Request $request): View|RedirectResponse
    {
        if (User::where('email', $request->query('email'))->exists()) {
            return redirect()->route('login')->with('success', 'You already have an account. Sign in to continue.');
        }

        return view('auth.register-complete', [
            'name' => (string) $request->query('name'),
            'email' => (string) $request->query('email'),
            'action' => $request->fullUrl(),
        ]);
    }

    public function complete(Request $request, PasswordPolicy $passwordPolicy, CurrentTeam $currentTeam): RedirectResponse
    {
        $email = (string) $request->query('email');

        if (User::where('email', $email)->exists()) {
            return redirect()->route('login')->with('success', 'You already have an account. Sign in to continue.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'account_for' => ['required', 'in:individual,business'],
            'business_name' => ['required_if:account_for,business', 'nullable', 'string', 'max:255'],
            'password' => $passwordPolicy->rules(extra: ['confirmed']),
        ], [
            'business_name.required_if' => 'Enter your business or team name.',
        ]);

        $businessName = $validated['account_for'] === 'business' ? $validated['business_name'] : null;
        $user = $this->signup->createAccount($validated['name'], $email, $validated['password'], $businessName, is_string($request->query('terms')) ? $request->query('terms') : null);

        Auth::login($user);
        $request->session()->regenerate();

        if ($businessName !== null) {
            $currentTeam->switch($user, $user->teams()->first());
        }

        return $this->plans->billingEnabled()
            ? redirect()->route('workspace.setup', SetupController::preferences($request))
            : redirect()->route('sites.index')->with('success', 'Welcome to Lifna. Your account is ready.');
    }
}
