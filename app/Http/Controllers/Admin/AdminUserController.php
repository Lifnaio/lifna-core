<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\InterestRegistration;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\PasswordPolicy;
use App\Services\TwoFactorAuthentication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class AdminUserController extends Controller
{
    public function index(Request $request): View
    {
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $status = $request->string('status')->toString();

        $users = User::withCount('sites')
            ->with(['ownedAgency', 'agencies', 'activeBillingDeals'])
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('email', 'like', '%' . $search . '%')))
            ->when($status === 'active', fn ($query) => $query->whereNull('blocked_at'))
            ->when($status === 'blocked', fn ($query) => $query->whereNotNull('blocked_at'))
            ->when($status === 'no-2fa', fn ($query) => $query->whereNull('two_factor_confirmed_at'))
            ->when($status === 'discounted', fn ($query) => $query->whereHas('activeBillingDeals'))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.users.index', ['users' => $users, 'search' => $search, 'status' => $status]);
    }

    public function store(Request $request, PasswordPolicy $passwordPolicy): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'account_type' => ['required', Rule::in(['customer', 'agency', 'admin'])],
            'password' => $passwordPolicy->rules(required: false),
        ]);

        $temporaryPassword = $validated['password'] ?? $this->temporaryPassword();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($temporaryPassword),
            'account_type' => $validated['account_type'],
            'company_name' => $validated['company_name'] ?? null,
            'email_verified_at' => now(),
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
        ]);

        $this->syncPrimaryRole($user, $validated['account_type']);

        return redirect()
            ->route('admin.users')
            ->with('success', "Created {$user->email}.")
            ->with('temporary_password', $temporaryPassword)
            ->with('temporary_password_email', $user->email);
    }

    public function createFromInterest(InterestRegistration $registration): RedirectResponse
    {
        $existing = User::where('email', $registration->email)->first();

        if ($existing) {
            return redirect()
                ->route('admin.users')
                ->with('info', "{$registration->email} already has a Lifna account.");
        }

        $accountType = $registration->account_type === 'agency' ? 'agency' : 'customer';
        $temporaryPassword = $this->temporaryPassword();

        $user = User::create([
            'name' => $registration->name,
            'email' => $registration->email,
            'password' => Hash::make($temporaryPassword),
            'account_type' => $accountType,
            'company_name' => $registration->company,
            'email_verified_at' => now(),
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
        ]);

        $this->syncPrimaryRole($user, $accountType);

        return redirect()
            ->route('admin.users')
            ->with('success', "Created {$user->email} from interest registration.")
            ->with('temporary_password', $temporaryPassword)
            ->with('temporary_password_email', $user->email);
    }

    public function resetPassword(User $user): RedirectResponse
    {
        $temporaryPassword = $this->temporaryPassword();

        $user->forceFill([
            'password' => Hash::make($temporaryPassword),
            'remember_token' => null,
        ])->save();

        return redirect()
            ->route('admin.users')
            ->with('success', "Reset {$user->email}.")
            ->with('temporary_password', $temporaryPassword)
            ->with('temporary_password_email', $user->email);
    }

    public function sendPasswordResetLink(User $user): RedirectResponse
    {
        $status = Password::sendResetLink(['email' => $user->email]);

        if ($status === Password::RESET_LINK_SENT) {
            return redirect()
                ->route('admin.users')
                ->with('success', "Sent a one-time password reset link to {$user->email}.");
        }

        return redirect()
            ->route('admin.users')
            ->withErrors(['user' => "Could not send a password reset link to {$user->email}. Please try again shortly."]);
    }

    public function resetTwoFactor(User $user, TwoFactorAuthentication $twoFactor): RedirectResponse
    {
        $twoFactor->disable($user);

        return redirect()
            ->route('admin.users')
            ->with('success', "Removed two-factor authentication from {$user->email}. They will set it up again when they next sign in.");
    }

    public function block(Request $request, User $user): RedirectResponse
    {
        if ($request->user()?->is($user)) {
            return back()->withErrors(['user' => 'You cannot block your own admin account.']);
        }

        $user->forceFill(['blocked_at' => now()])->save();

        return redirect()
            ->route('admin.users')
            ->with('success', "Blocked {$user->email}.");
    }

    public function unblock(User $user): RedirectResponse
    {
        $user->forceFill(['blocked_at' => null])->save();

        return redirect()
            ->route('admin.users')
            ->with('success', "Unblocked {$user->email}.");
    }

    public function confirmDelete(Request $request, User $user): View|RedirectResponse
    {
        if ($request->user()?->is($user)) {
            return redirect()
                ->route('admin.users')
                ->withErrors(['user' => 'You cannot delete your own admin account.']);
        }

        $user->load([
            'sites' => fn ($query) => $query
                ->withCount('environments')
                ->latest(),
        ]);
        $user->loadCount('sites');

        return view('admin.users.confirm-delete', ['user' => $user]);
    }

    public function destroy(Request $request, User $user, DeletionService $deletionService): RedirectResponse
    {
        if ($request->user()?->is($user)) {
            return back()->withErrors(['user' => 'You cannot delete your own admin account.']);
        }

        $rules = [
            'confirm' => ['required', 'in:DELETE USER'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];

        if ($user->sites()->exists()) {
            $rules['delete_sites'] = ['accepted'];
        }

        $validated = $request->validate($rules);

        $email = $user->email;
        $reason = trim('Admin deletion by ' . $request->user()->email . '. ' . ($validated['reason'] ?? ''));
        $deletionRequest = $deletionService->requestAccountDeletion($user, $reason, $request->user(), now());

        $deletionService->processAccountDeletion($deletionRequest);

        if ($deletionRequest->isWaiting()) {
            return redirect()
                ->route('admin.users')
                ->with('warning', "Deleting {$email} is waiting for a server. {$deletionRequest->waiting_reason} Lifna tries again every hour.");
        }

        if (User::withTrashed()->whereKey($user->id)->exists()) {
            return redirect()
                ->route('admin.users')
                ->with('error', "Deletion for {$email} could not be completed. Check deletion request #{$deletionRequest->id}.");
        }

        return redirect()
            ->route('admin.users')
            ->with('success', "Deleted {$email} and associated sites.");
    }

    private function syncPrimaryRole(User $user, string $accountType): void
    {
        foreach (['customer', 'agency', 'admin'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $user->syncRoles([$accountType]);
    }

    private function temporaryPassword(): string
    {
        return 'Lifna-' . Str::random(18) . '7!';
    }
}
