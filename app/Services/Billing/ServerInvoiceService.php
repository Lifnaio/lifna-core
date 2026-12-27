<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\ServerBillingPeriod;
use App\Models\ServerInvoice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ExchangeRates;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ServerInvoiceService
{
    public function __construct(
        private readonly ServerFeeCalculator $calculator,
        private readonly ExchangeRates $rates,
        private readonly PlanCatalogue $plans,
    ) {}

    /** @return \Illuminate\Support\Collection<array-key, mixed> */
    public function customersBilledIn(CarbonImmutable $month): \Illuminate\Support\Collection
    {
        return $this->periodsQuery($month->startOfMonth())->distinct()->pluck('user_id');
    }

    /**
     * Who pays for this person's servers that month: each workspace that has bought a plan pays for its own, and the
     * person (null) pays for the rest.
     *
     * @return list<Workspace|null>
     */
    public function payers(User $user, CarbonImmutable $month): array
    {
        $ids = $this->periodsQuery($month->startOfMonth())->where('user_id', $user->id)->whereNotNull('workspace_id')->distinct()->pluck('workspace_id');
        $workspaces = Workspace::whereKey($ids)->orderBy('id')->get()->filter(fn (Workspace $workspace): bool => $workspace->paysForServers());

        return [null, ...array_values($workspaces->all())];
    }

    /**
     * Builds the customer's invoice for a calendar month from their servers' billing periods. A draft is
     * rebuilt from scratch; once sent to Stripe it is left as it was.
     */
    public function build(User $user, CarbonImmutable $month, ?Workspace $payer = null): ?ServerInvoice
    {
        $start = $month->startOfMonth();
        $existing = ServerInvoice::where('user_id', $user->id)->where('workspace_id', $payer?->id)->whereDate('period_start', $start->toDateString())->first();
        if ($existing !== null && $existing->status !== 'draft') {
            return $existing;
        }

        $totals = $this->calculate($user, $start, [$payer]);
        if ($totals['lines'] === []) {
            $existing?->delete();

            return null;
        }

        return DB::transaction(function () use ($user, $start, $existing, $totals, $payer): ServerInvoice {
            $invoice = $existing ?? new ServerInvoice(['user_id' => $user->id, 'workspace_id' => $payer?->id, 'period_start' => $start->toDateString()]);
            $invoice->fill([
                'period_end' => $start->endOfMonth()->toDateString(),
                'server_cost_pence' => $totals['server_cost_pence'],
                'management_fee_pence' => $totals['management_fee_pence'],
                'cover_pence' => $totals['cover_pence'],
                'subtotal_pence' => $totals['subtotal_pence'],
                'vat_percent' => $totals['vat_percent'],
                'vat_pence' => $totals['vat_pence'],
                'total_pence' => $totals['total_pence'],
                'status' => 'draft',
            ])->save();
            $invoice->lines()->delete();
            $invoice->lines()->createMany($totals['lines']);

            return $invoice->load('lines');
        });
    }

    /**
     * What the customer owes for a month, without saving anything. For the current month, servers still
     * running are counted to the month's end, so it reads as a projection. Without payers, it is the total for all of them.
     *
     * @param  list<Workspace|null>|null  $payers
     * @return array{lines: list<array<string, mixed>>, server_cost_pence: int, management_fee_pence: int, cover_pence: int, subtotal_pence: int, vat_percent: float, vat_pence: int, total_pence: int}
     */
    public function calculate(User $user, CarbonImmutable $month, ?array $payers = null): array
    {
        $start = $month->startOfMonth();
        $end = $start->endOfMonth()->startOfDay();
        $daysInMonth = $start->daysInMonth;
        $agreed = FeeTerms::for($user);
        $billedElsewhere = $payers === null ? collect() : $this->linesInvoicedElsewhere($user, $start, $payers);
        // Euro costs are converted at the rate on the day the invoice is raised, the 1st of the next month.
        $rateDay = $end->addDay()->min(now()->toImmutable()->startOfDay());
        $vatPercent = $this->plans->chargesVat() ? FeeTerms::number('vat_percent') : 0.0;
        $defaultPartnerCost = (int) FeeTerms::number('cover_partner_cost_pence');

        $lines = [];
        foreach ($this->periodsQuery($start)->where('user_id', $user->id)->with('workspace')->orderBy('starts_at')->get() as $period) {
            $payer = $period->workspace?->paysForServers() ? $period->workspace_id : null;
            if ($payers !== null && ! in_array($payer, array_map(fn (?Workspace $workspace): ?int => $workspace?->id, $payers), true)) {
                continue;
            }
            $terms = $period->workspace?->coversManagementIn($start) ? $agreed->withoutManagementFee() : $agreed;
            $from = $period->starts_at->toImmutable()->startOfDay()->max($start);
            // The day a period ends belongs to the next one, so a same-day resize isn't charged twice.
            $until = $period->ends_at !== null ? $period->ends_at->toImmutable()->startOfDay()->min($end->addDay()) : $end->addDay();
            $days = (int) round($from->diffInDays($until));
            if ($days <= 0) {
                continue;
            }
            if ($this->alreadyInvoiced($billedElsewhere, $period, $from, $until->subDay())) {
                continue;
            }

            $rate = $this->rates->rateOn($period->cost_currency, $rateDay);
            $monthlyCost = $this->calculator->toGbpPence($period->monthly_cost_minor, $period->cost_currency, $rate['rate']);
            $fee = $this->calculator->managementFee($monthlyCost, $terms);
            $partnerCost = $period->cover_enabled && FeeTerms::coverOffered() ? ($period->cover_partner_cost_pence ?? $defaultPartnerCost) : null;
            $passedThrough = $period->cost_passed_through;

            $serverCost = $this->calculator->prorate($monthlyCost, $days, $daysInMonth);
            $feePence = $this->calculator->prorate($fee['fee_pence'], $days, $daysInMonth);
            $coverPence = $partnerCost !== null ? $this->calculator->prorate($this->calculator->coverAddon($partnerCost, $terms), $days, $daysInMonth) : 0;

            $lines[] = [
                'server_id' => $period->server_id,
                'server_name' => $period->server_name,
                'server_type' => $period->server_type,
                'starts_on' => $from->toDateString(),
                'ends_on' => $until->subDay()->toDateString(),
                'days_billed' => $days,
                'days_in_month' => $daysInMonth,
                'monthly_cost_minor' => $period->monthly_cost_minor,
                'cost_currency' => $period->cost_currency,
                'exchange_rate' => $rate['rate'],
                'exchange_rate_date' => $rate['date']?->toDateString(),
                'cost_passed_through' => $passedThrough,
                'server_cost_pence' => $serverCost,
                'management_percent' => $terms->managementPercent,
                'management_minimum_pence' => $terms->managementMinimumPence,
                'management_fee_pence' => $feePence,
                'minimum_applied' => $fee['minimum_applied'],
                'cover_partner_cost_pence' => $partnerCost,
                'cover_margin_percent' => $partnerCost !== null ? $terms->coverMarginPercent : null,
                'cover_pence' => $coverPence,
                'total_pence' => ($passedThrough ? $serverCost : 0) + $feePence + $coverPence,
            ];
        }

        $chargedCost = array_sum(array_map(fn (array $line): int => $line['cost_passed_through'] ? $line['server_cost_pence'] : 0, $lines));
        $fees = array_sum(array_column($lines, 'management_fee_pence'));
        $cover = array_sum(array_column($lines, 'cover_pence'));
        // Stripe works out VAT on each invoice item and adds them up, so this does the same to match it.
        $vat = array_sum(array_map(fn (int $amount): int => (int) round($amount * $vatPercent / 100), $this->chargeableAmounts($lines)));

        return [
            'lines' => $lines,
            'server_cost_pence' => $chargedCost,
            'management_fee_pence' => $fees,
            'cover_pence' => $cover,
            'subtotal_pence' => $chargedCost + $fees + $cover,
            'vat_percent' => $vatPercent,
            'vat_pence' => $vat,
            'total_pence' => $chargedCost + $fees + $cover + $vat,
        ];
    }

    /**
     * The separate amounts the invoice is charged as: each server's cost, fee and cover.
     *
     * @param  iterable<array{cost_passed_through: bool, server_cost_pence: int, management_fee_pence: int, cover_pence: int}|\App\Models\ServerInvoiceLine>  $lines
     * @return list<int>
     */
    public function chargeableAmounts(iterable $lines): array
    {
        $amounts = [];
        foreach ($lines as $line) {
            foreach ([$line['cost_passed_through'] ? $line['server_cost_pence'] : 0, $line['management_fee_pence'], $line['cover_pence']] as $amount) {
                if (is_int($amount) && $amount > 0) {
                    $amounts[] = $amount;
                }
            }
        }

        return $amounts;
    }

    /**
     * Lines on an invoice already sent for this month to someone else, such as the person before their workspace had a
     * plan. Building the month again must not charge for the same days twice.
     *
     * @param  list<Workspace|null>  $payers
     * @return \Illuminate\Support\Collection<int, \App\Models\ServerInvoiceLine>
     */
    private function linesInvoicedElsewhere(User $user, CarbonImmutable $start, array $payers): \Illuminate\Support\Collection
    {
        $ids = array_map(fn (?Workspace $workspace): ?int => $workspace?->id, $payers);

        return ServerInvoice::with('lines')->where('user_id', $user->id)->whereDate('period_start', $start->toDateString())->where('status', '!=', 'draft')->get()
            ->reject(fn (ServerInvoice $invoice): bool => in_array($invoice->workspace_id, $ids, true))
            ->flatMap(fn (ServerInvoice $invoice) => $invoice->lines)->values();
    }

    /**
     * A server that changed workspace part way through the month has days with each, so only the days that overlap count.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\ServerInvoiceLine>  $lines
     */
    private function alreadyInvoiced(\Illuminate\Support\Collection $lines, ServerBillingPeriod $period, CarbonImmutable $from, CarbonImmutable $lastDay): bool
    {
        return $period->server_id !== null && $lines->contains(fn (\App\Models\ServerInvoiceLine $line): bool => $line->server_id === $period->server_id
            && $line->starts_on->toDateString() <= $lastDay->toDateString() && $line->ends_on->toDateString() >= $from->toDateString());
    }

    /** @return \Illuminate\Database\Eloquent\Builder<ServerBillingPeriod> */
    private function periodsQuery(CarbonImmutable $start): \Illuminate\Database\Eloquent\Builder
    {
        return ServerBillingPeriod::query()
            ->where('starts_at', '<', $start->addMonth())
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $start->addDay()));
    }
}
