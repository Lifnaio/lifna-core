<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

/** What Stripe says a change costs today. Amounts are its own, never worked out here. */
final readonly class PlanChangePreview
{
    public function __construct(
        public int $dueNowPence,
        public int $taxPence,
        public string $currency,
        /** Sent back with the change so Stripe charges exactly what was shown. */
        public int $prorationDate,
    ) {}
}
