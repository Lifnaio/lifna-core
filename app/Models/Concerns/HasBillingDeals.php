<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\BillingDeal;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** Free billing and discounts, which belong to a person or a team and never to one site. */
trait HasBillingDeals
{
    /** @return MorphMany<BillingDeal, $this> */
    public function billingDeals(): MorphMany
    {
        return $this->morphMany(BillingDeal::class, 'dealable');
    }

    /** @return MorphMany<BillingDeal, $this> newest first, so the first is the one that applies */
    public function activeBillingDeals(): MorphMany
    {
        return $this->billingDeals()->active()->latest('id');
    }
}
