<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Notifications\EmailChangeLinkNotification;
use App\Notifications\EmailChangeRequestedNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/** Accounts are matched by email address (GitHub sign-in, team invitations), so an address only counts once its owner opens the link sent to it. */
class EmailChangeService
{
    public const int LINK_EXPIRES_IN_MINUTES = 60;

    public function request(User $user, string $email): void
    {
        $url = URL::temporarySignedRoute('account.email.confirm', now()->addMinutes(self::LINK_EXPIRES_IN_MINUTES), [
            'user' => $user->id,
            'email' => $email,
            'from' => $this->fingerprint($user),
        ]);

        Notification::route('mail', $email)->notify(new EmailChangeLinkNotification($url));
        $user->notify(new EmailChangeRequestedNotification($email));
    }

    public function confirm(User $user, string $email, string $from): bool
    {
        if (! hash_equals($this->fingerprint($user), $from) || User::withTrashed()->where('email', $email)->whereKeyNot($user->id)->exists()) {
            return false;
        }

        try {
            return $user->update(['email' => $email, 'email_verified_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    // Tied to the current address and password, so a link stops working once it is used or the password changes.
    private function fingerprint(User $user): string
    {
        return hash('sha256', $user->email . '|' . $user->password);
    }
}
