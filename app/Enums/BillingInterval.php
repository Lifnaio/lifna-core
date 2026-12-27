<?php

declare(strict_types=1);

namespace App\Enums;

use Illuminate\Support\Carbon;

/** How often a workspace plan is paid for. The values are Stripe's own. */
enum BillingInterval: string
{
    case Month = 'month';
    case Year = 'year';

    /** "£35 a month", "£350 a year". */
    public function per(): string
    {
        return "a {$this->value}";
    }

    /** "monthly" or "yearly". */
    public function adverb(): string
    {
        return "{$this->value}ly";
    }

    public function months(): int
    {
        return $this === self::Year ? 12 : 1;
    }

    public function after(Carbon $date, int $times = 1): Carbon
    {
        return $date->copy()->addMonthsNoOverflow($times * $this->months());
    }

    public function before(Carbon $date): Carbon
    {
        return $date->copy()->subMonthsNoOverflow($this->months());
    }
}
