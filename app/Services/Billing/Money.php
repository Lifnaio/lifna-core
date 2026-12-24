<?php

declare(strict_types=1);

namespace App\Services\Billing;

final class Money
{
    /** Pounds without empty pence: "£10", "£12.50". */
    public static function short(int $pence): string
    {
        return ($pence < 0 ? '−' : '') . '£' . str_replace('.00', '', number_format(abs($pence) / 100, 2));
    }

    public static function full(int $pence): string
    {
        return ($pence < 0 ? '−' : '') . '£' . number_format(abs($pence) / 100, 2);
    }
}
