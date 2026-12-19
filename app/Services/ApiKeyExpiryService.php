<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Notifications\ApiKeyExpiringNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Emails admins before a platform API key expires. The keys can't report their own expiry,
 * so the date is set alongside each key in config.
 */
class ApiKeyExpiryService
{
    public const REMIND_AT_DAYS = [30, 7, 1];

    /** @var array<string, array{config: string, used_for: string}> */
    private const KEYS = [
        'LIFNA_BUNNY_API_KEY' => [
            'config' => 'lifna.bunny.api_key_expires_at',
            'used_for' => 'Pod DNS records and the Bunny CDN',
        ],
    ];

    /** @return int Notifications sent */
    public function checkAll(): int
    {
        $sent = 0;
        foreach (self::KEYS as $variable => $key) {
            $expiresAt = $this->expiryDate($variable, config($key['config']));
            if (! $expiresAt instanceof CarbonImmutable) {
                continue;
            }

            $daysLeft = (int) now()->startOfDay()->diffInDays($expiresAt, false);
            // Daily once expired: by then something has already stopped working.
            if (in_array($daysLeft, self::REMIND_AT_DAYS, true) || $daysLeft <= 0) {
                Notification::send(User::administrators(), new ApiKeyExpiringNotification($variable, $key['used_for'], $expiresAt, $daysLeft));
                $sent++;
            }
        }

        return $sent;
    }

    private function expiryDate(string $variable, mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', trim($value));
        } catch (\Throwable) {
            $date = null;
        }
        if (! $date instanceof CarbonImmutable) {
            Log::warning("{$variable}_EXPIRES_AT is not a YYYY-MM-DD date", ['value' => $value]);

            return null;
        }

        return $date;
    }
}
