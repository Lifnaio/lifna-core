<?php

declare(strict_types=1);

namespace App\Services\Legal;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who has agreed to which version of the terms. The user row holds the latest version for the check on every page;
 * consent_records keeps every acceptance and every notice sent.
 */
class TermsAcceptance
{
    public function version(): string
    {
        return config()->string('lifna.legal.terms_version');
    }

    /**
     * The last day an existing customer can make changes without accepting the current version. It counts from the day we
     * emailed them, because the terms promise that much notice; null until then.
     */
    public function deadline(User $user): ?Carbon
    {
        $notice = $user->consentRecords()->where('type', 'terms_notice')->where('version', $this->version())->oldest('id')->first();

        return $notice?->created_at === null ? null : $this->deadlineFrom($notice->created_at);
    }

    public function deadlineFrom(Carbon $emailedAt): Carbon
    {
        return $emailedAt->copy()->addDays(config()->integer('lifna.legal.terms_notice_days'))->endOfDay();
    }

    /** Administrators act for Lifna, so they are never asked. */
    public function isOutstanding(User $user): bool
    {
        return $user->terms_version !== $this->version() && ! $user->isAdmin();
    }

    /** A new account agrees before its first page. A customer who agreed to earlier terms has until the deadline. */
    public function blocks(User $user): bool
    {
        return $this->isOutstanding($user) && (! $user->hasAcceptedTerms() || $this->deadline($user)?->isPast() === true);
    }

    /** $version is what the person was shown, when that was earlier than now. */
    public function record(User $user, ?string $version = null): void
    {
        DB::transaction(function () use ($user, $version): void {
            $user->recordConsent('terms', $version ?? $this->version());
            $user->recordConsent('privacy', config()->string('lifna.legal.privacy_version'));
            $user->recordConsent('dpa', config()->string('lifna.legal.dpa_version'));
            $user->update([
                'terms_version' => $version ?? $this->version(),
                'terms_accepted_at' => now(), 'privacy_accepted_at' => now(), 'dpa_accepted_at' => now(),
            ]);
        });
    }
}
