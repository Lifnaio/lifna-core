<?php

namespace App\Services;

use App\Models\Agency;
use App\Models\AgencyPayoutLedger;
use App\Models\Site;

class AgencyPayoutService
{
    public function accrueMonthlyMarkup(Site $site, string $period): ?AgencyPayoutLedger
    {
        if (! $site->agency_id || ! $site->agency_markup) {
            return null;
        }

        $markupPence = (int) ($site->agency_markup['markup_pence'] ?? 0);
        if ($markupPence <= 0) {
            return null;
        }

        $existing = AgencyPayoutLedger::where('agency_id', $site->agency_id)
            ->where('site_id', $site->id)
            ->where('period', $period)
            ->where('type', 'markup_accrual')
            ->first();

        if ($existing) {
            return $existing;
        }

        $markupAmount = $markupPence / 100;

        $entry = AgencyPayoutLedger::create([
            'agency_id' => $site->agency_id,
            'type' => 'markup_accrual',
            'amount' => $markupAmount,
            'description' => "Markup for {$site->name} ({$period})",
            'site_id' => $site->id,
            'period' => $period,
            'status' => 'pending',
        ]);

        // Update agency payout balance
        $site->agency->increment('payout_balance', $markupAmount);

        return $entry;
    }

    public function calculateMonthlyPayouts(string $period): void
    {
        Agency::with(['sites' => function ($q): void {
            $q->where('billing_status', 'active');
        }])->each(function (Agency $agency) use ($period): void {
            foreach ($agency->sites as $site) {
                $this->accrueMonthlyMarkup($site, $period);
            }
        });
    }

    public function recordPayout(Agency $agency, float $amount, string $reference): AgencyPayoutLedger
    {
        $entry = AgencyPayoutLedger::create([
            'agency_id' => $agency->id,
            'type' => 'payout',
            'amount' => -$amount,
            'description' => "Monthly payout {$reference}",
            'reference' => $reference,
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        $agency->decrement('payout_balance', $amount);

        return $entry;
    }

    public function getPendingBalance(Agency $agency): float
    {
        return $agency->pendingPayoutBalance();
    }
}
