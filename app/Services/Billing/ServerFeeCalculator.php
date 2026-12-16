<?php

declare(strict_types=1);

namespace App\Services\Billing;

/**
 * All amounts are whole pence. Rounding happens once per step, half away from zero.
 */
class ServerFeeCalculator
{
    /**
     * @return array{fee_pence: int, minimum_applied: bool}
     */
    public function managementFee(int $serverCostPence, FeeTerms $terms): array
    {
        $exact = $serverCostPence * $terms->managementPercent / 100;

        // Compared before rounding, so £166.66 (£24.999) counts as below the minimum and £166.67 doesn't.
        return $exact < $terms->managementMinimumPence
            ? ['fee_pence' => $terms->managementMinimumPence, 'minimum_applied' => true]
            : ['fee_pence' => (int) round($exact), 'minimum_applied' => false];
    }

    public function coverAddon(int $partnerCostPence, FeeTerms $terms): int
    {
        return (int) round($partnerCostPence * (1 + $terms->coverMarginPercent / 100));
    }

    public function toGbpPence(int $amountMinor, string $currency, float $rateToGbp): int
    {
        return strtoupper($currency) === 'GBP' ? $amountMinor : (int) round($amountMinor * $rateToGbp);
    }

    // Monthly amounts are charged for the share of the month's days the server was billable.
    public function prorate(int $monthlyPence, int $daysBilled, int $daysInMonth): int
    {
        if ($daysBilled >= $daysInMonth) {
            return $monthlyPence;
        }

        return (int) round($monthlyPence * max(0, $daysBilled) / $daysInMonth);
    }
}
