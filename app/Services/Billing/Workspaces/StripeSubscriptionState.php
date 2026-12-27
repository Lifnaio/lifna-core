<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Enums\BillingInterval;
use Illuminate\Support\Carbon;

/** A subscription as Stripe has it now. */
final readonly class StripeSubscriptionState
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $status,
        public string $priceId,
        public int $pricePence,
        public string $currency,
        public ?Carbon $trialEndsAt,
        public ?Carbon $periodEndsAt,
        public ?Carbon $cancelsAt,
        public ?Carbon $endedAt,
        public ?string $cardBrand = null,
        public ?string $cardLastFour = null,
        /** The launch-price payments checkout promised, or 0. */
        public int $launchMonths = 0,
        public BillingInterval $interval = BillingInterval::Month,
    ) {}
}
