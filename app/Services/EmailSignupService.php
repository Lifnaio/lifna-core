<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AccountExistsNotification;
use App\Notifications\EmailSignupLinkNotification;
use App\Services\Legal\TermsAcceptance;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

class EmailSignupService
{
    public const LINK_EXPIRES_IN_MINUTES = 60;

    /** @param  array<string, string|int>  $preferences  What the calculator knew, carried through the emailed link. */
    // The account is only created once the person opens the emailed link, so every account has a verified email
    // and the form never reveals whether an address is already registered.
    public function sendLink(string $name, string $email, array $preferences = []): void
    {
        $email = strtolower(trim($email));

        if (User::where('email', $email)->exists()) {
            Notification::route('mail', $email)->notify(new AccountExistsNotification);

            return;
        }

        $url = URL::temporarySignedRoute('register.complete', now()->addMinutes(self::LINK_EXPIRES_IN_MINUTES), [
            'email' => $email,
            'name' => trim($name),
            'terms' => $this->terms->version(),
            ...$preferences,
        ]);

        Notification::route('mail', $email)->notify(new EmailSignupLinkNotification($url));
    }

    public function __construct(private readonly TeamService $teams, private readonly TermsAcceptance $terms) {}

    public function createAccount(string $name, string $email, string $password, ?string $businessName = null, ?string $termsVersion = null): User
    {
        $businessName = filled($businessName) ? trim($businessName) : null;

        $user = User::create([
            'name' => $name,
            'email' => strtolower(trim($email)),
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'account_type' => 'customer',
            'company_name' => $businessName,
        ]);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $user->assignRole('customer');

        // A link sent before the version was added has none; the terms page asks that person instead.
        if ($termsVersion !== null) {
            $this->terms->record($user, $termsVersion);
        }

        if ($businessName !== null) {
            $this->teams->create($user, $businessName);
        }

        return $user;
    }
}
