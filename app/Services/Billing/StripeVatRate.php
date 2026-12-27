<?php

declare(strict_types=1);

namespace App\Services\Billing;

use Laravel\Cashier\Cashier;
use Stripe\StripeClient;

class StripeVatRate
{
    /** The id of Stripe's UK VAT rate at this percentage, created the first time it is needed. */
    public function id(float $percent): string
    {
        $stripe = app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
        foreach ($stripe->taxRates->all(['active' => true, 'limit' => 100])->data as $rate) {
            if ($rate->display_name === 'VAT' && ! $rate->inclusive && abs((float) $rate->percentage - $percent) < 0.001) {
                return $rate->id;
            }
        }

        return $stripe->taxRates->create(['display_name' => 'VAT', 'percentage' => $percent, 'inclusive' => false, 'country' => 'GB', 'jurisdiction' => 'GB'])->id;
    }
}
