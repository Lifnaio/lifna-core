<?php

declare(strict_types=1);

namespace App\Services\Demo;

/**
 * A demo install runs on example data with every outside service simulated. It is switched on per
 * preview environment and can never be on in production, so nothing here can touch real customers.
 */
class DemoMode
{
    public static function enabled(): bool
    {
        return (bool) config('lifna.demo.enabled') && ! app()->environment('production');
    }

    /** Why a demo command must not run here, or null when it may. */
    public static function refusal(): ?string
    {
        if (app()->environment('production')) {
            return 'APP_ENV is production. Demo data is never seeded or reset in production.';
        }

        if (! config('lifna.demo.enabled')) {
            return 'LIFNA_DEMO_ENABLED is off on this install.';
        }

        return null;
    }

    public static function registrationOpen(): bool
    {
        if (! self::enabled()) {
            return true;
        }

        return (bool) config('lifna.demo.registration');
    }

    public static function email(string $localPart): string
    {
        return $localPart . '@' . config()->string('lifna.demo.email_domain');
    }
}
