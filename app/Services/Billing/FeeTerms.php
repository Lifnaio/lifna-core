<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\User;

final readonly class FeeTerms
{
    public function __construct(
        public float $managementPercent,
        public int $managementMinimumPence,
        public float $coverMarginPercent,
    ) {}

    public static function defaults(): self
    {
        return new self(
            self::number('management_percent'),
            (int) self::number('management_minimum_pence'),
            self::number('cover_margin_percent'),
        );
    }

    public static function number(string $key): float
    {
        $value = config("lifna.server_billing.{$key}");

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * The customer's negotiated terms, falling back to the global ones for anything they haven't agreed.
     */
    public static function for(User $user): self
    {
        $defaults = self::defaults();

        return new self(
            $user->management_fee_percent !== null ? (float) $user->management_fee_percent : $defaults->managementPercent,
            $user->management_fee_minimum_pence ?? $defaults->managementMinimumPence,
            $user->cover_margin_percent !== null ? (float) $user->cover_margin_percent : $defaults->coverMarginPercent,
        );
    }
}
