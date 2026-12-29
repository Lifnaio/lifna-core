<?php

declare(strict_types=1);

namespace App\Enums;

/** Whether a local DDEV project has really signed in with its access token. */
enum LocalConnectionState: string
{
    case Unverified = 'unverified';
    case Verified = 'verified';
    case Failed = 'failed';
    case Expired = 'expired';
    case Revoked = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::Unverified => 'Waiting for your project',
            self::Verified => 'Connected',
            self::Failed => 'Connection failed',
            self::Expired => 'Expired',
            self::Revoked => 'Revoked',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Unverified => 'warning',
            self::Verified => 'success',
            self::Failed => 'danger',
            self::Expired, self::Revoked => 'neutral',
        };
    }

    public function isUsable(): bool
    {
        return ! in_array($this, [self::Expired, self::Revoked], true);
    }
}
