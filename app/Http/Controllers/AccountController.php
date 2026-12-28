<?php

namespace App\Http\Controllers;

use App\Models\McpGrant;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\EmailChangeService;
use App\Services\Mcp\McpOAuthService;
use App\Services\Notifications\NotificationPreferences;
use App\Services\PasswordPolicy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AccountController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $user->dataExportRequests ?? collect();

        abort_unless($user instanceof User, 403);

        $cliTokens = $user->localAccessTokens()
            ->whereNull('site_id')
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()
            ->get()
            ->filter(fn ($token): bool => in_array('shell', $token->abilities ?? [], true))
            ->values();

        $mcpGrants = $user->mcpGrants()->active()->with('client')->latest('last_used_at')->get();

        $tab = $request->query('tab');
        $tab = in_array($tab, ['profile', 'security', 'notifications', 'connected', 'privacy'], true) ? $tab : 'profile';

        return view('account.index', [
            'user' => $user, 'cliTokens' => $cliTokens, 'mcpGrants' => $mcpGrants, 'tab' => $tab,
            'notifications' => $tab === 'notifications' ? app(NotificationPreferences::class)->page($request, $user) : null,
        ]);
    }

    public function mcpGrantActivity(Request $request, McpGrant $grant): View
    {
        $user = $request->user();
        abort_unless($user instanceof User && $grant->user_id === $user->id, 404);

        return view('account.ai-connection', [
            'grant' => $grant->load('client'),
            'calls' => $grant->toolCalls()->with('site')->latest('id')->limit(200)->get(),
        ]);
    }

    public function revokeMcpGrant(Request $request, McpGrant $grant, McpOAuthService $oauth): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $grant->user_id === $user->id, 404);

        $oauth->revoke($grant);

        return back()->with('success', 'AI assistant disconnected.');
    }

    public function updateProfile(Request $request, EmailChangeService $emailChange): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $request->merge(['email' => Str::lower(trim($request->string('email')->toString()))]);
        $changesEmail = $request->input('email') !== Str::lower($user->email);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => [Rule::requiredIf($changesEmail), 'nullable', Rule::when($changesEmail, ['current_password'])],
        ], [
            'current_password.required' => 'Enter your current password to change your email address.',
        ]);

        $user->update(['name' => $validated['name']]);

        if ($changesEmail) {
            $emailChange->request($user, $validated['email']);

            return back()->with('success', "We sent a link to {$validated['email']}. Your email address changes when you open it.");
        }

        return back()->with('success', 'Account details updated.');
    }

    public function confirmEmail(Request $request, EmailChangeService $emailChange): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $request->integer('user') === $user->id, 403, 'Sign in to the account this link was made for, then open it again.');

        return $emailChange->confirm($user, $request->string('email')->toString(), $request->string('from')->toString())
            ? redirect()->route('account.show')->with('success', 'Email address changed.')
            : redirect()->route('account.show')->with('error', 'That link no longer works. Change your email address again to get a new one.');
    }

    public function updatePassword(Request $request, PasswordPolicy $passwordPolicy)
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => $passwordPolicy->rules(extra: ['confirmed']),
        ]);

        $request->user()->update([
            'password' => Hash::make($validated['password']),
        ]);

        return back()->with('success', 'Password updated.');
    }

    public function requestDeletion(Request $request, DeletionService $deletionService)
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'confirm' => ['required', 'in:DELETE MY ACCOUNT'],
        ]);

        $deletionRequest = $deletionService->requestAccountDeletion($request->user(), $validated['reason'] ?? null);
        PushDevice::query()->where('user_id', $request->user()?->getKey())->delete();
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('welcome')
            ->with('success', "Account deletion scheduled. Your data will be removed on {$deletionRequest->scheduled_for->format('d M Y')}. You have been logged out.");
    }
}
