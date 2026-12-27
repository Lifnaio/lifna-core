<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Server;
use App\Services\ExchangeRates;

/** What a server adds to a Lifna bill each month before VAT, at today's exchange rate. The invoice is the final word. */
class ServerMonthlyPrice
{
    public function __construct(private readonly ServerFeeCalculator $fees, private readonly ExchangeRates $rates) {}

    /** Null for a server the customer pays their own provider for, with nothing extra from Lifna. */
    public function pence(Server $server, ?FeeTerms $terms = null): ?int
    {
        $terms ??= FeeTerms::forWorkspace($server->workspace, $server->user);
        $cover = $server->cover_enabled === true && FeeTerms::coverOffered() ? $this->fees->coverAddon($server->cover_partner_cost_pence ?? (int) FeeTerms::number('cover_partner_cost_pence'), $terms) : 0;
        if (! $server->costIsPassedThrough()) {
            return $cover > 0 ? $cover : null;
        }
        if ($server->monthly_cost_minor === null) {
            return $server->monthly_price_pence;
        }
        $currency = $server->cost_currency ?? 'EUR';
        $cost = $this->fees->toGbpPence($server->monthly_cost_minor, $currency, $this->rates->toGbp($currency));

        return $cost + $this->fees->managementFee($cost, $terms)['fee_pence'] + $cover;
    }
}
