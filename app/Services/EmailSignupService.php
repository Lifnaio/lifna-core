<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\AccountExistsNotification;
use App\Notifications\EmailSignupLinkNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

class EmailSignupService
{
    public const LINK_EXPIRES_IN_MINUTES = 60;

    // The account is only created once the person opens the emailed link, so every account has a verified email
    // and the form never reveals whether an address is already registered.
    public function sendLink(string $name, string $email): void
    {
        $email = strtolower(trim($email));

        if (User::where('email', $email)->exists()) {
            Notification::route('mail', $email)->notify(new AccountExistsNotification);

            return;
        }

        $url = URL::temporarySignedRoute('register.complete', now()->addMinutes(self::LINK_EXPIRES_IN_MINUTES), [
            'email' => $email,
            'name' => trim($name),
        ]);

        Notification::route('mail', $email)->notify(new EmailSignupLinkNotification($url));
    }

    public function createAccount(string $name, string $email, string $password): User
    {
        $user = User::create([
            'name' => $name,
            'email' => strtolower(trim($email)),
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'account_type' => 'customer',
            'terms_accepted_at' => now(),
            'privacy_accepted_at' => now(),
        ]);

        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
        $user->assignRole('customer');

        return $user;
    }
}
