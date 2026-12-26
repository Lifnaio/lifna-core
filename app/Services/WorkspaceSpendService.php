<?php

namespace App\Services;

use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Billing\ServerInvoiceService;
use App\Services\Billing\ServerMonthlyPrice;
use Illuminate\Database\Eloquent\Collection;

/**
 * Monthly usage and estimated spend for a set of sites, using the same prices
 * the Live plan, add-on blocks, Meilisearch, RabbitMQ and CDN overage are billed at.
 *
 * @phpstan-type SpendRow array{site: Site, deal: ?BillingDeal, discount_pence: int, plan: string, plan_label: string, plan_tone: string, plan_pence: int, addons_pence: int, overage_pence: int, total_pence: int, unique_visitors: int|null, measured_days: int, gone_live: bool, visitor_allowance: int|null, storage_mb: float|null, storage_quota_mb: int|null, bandwidth_gb: float}
 * @phpstan-type ServerCost array{server: Server, pence: int, full_month_pence: int, billed_from: ?string, shares: array<int, int>}
 */
class WorkspaceSpendService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly UsageService $usage,
        private readonly BillingDealResolver $deals,
        private readonly VisitorCountService $visitors,
        private readonly ServerInvoiceService $invoices,
        private readonly ServerMonthlyPrice $prices,
    ) {}

    /**
     * @param  Collection<int, Site>  $sites
     * @return array{rows: \Illuminate\Support\Collection<int, SpendRow>, total_pence: int, plan_pence: int, discount_pence: int, addons_pence: int, overage_pence: int, live_sites: int, trial_sites: int, per_site_plans: int, unique_visitors: int|null, counted_sites: int, storage_mb: float, bandwidth_gb: float}
     */
    public function summarise(Collection $sites): array
    {
        $sites->loadMissing(['currentUsage', 'productionEnvironment', 'server', 'environments.server']);
        $traffic = $this->visitors->monthToDate(array_values($sites->map(fn (Site $site): int => $site->id)->all()));
        $rows = $sites->toBase()->map(fn (Site $site): array => $this->siteRow($site, $traffic))->sortByDesc('total_pence')->values();

        $summary = [
            'rows' => $rows,
            'total_pence' => 0,
            'plan_pence' => 0,
            'discount_pence' => 0,
            'addons_pence' => 0,
            'overage_pence' => 0,
            'live_sites' => 0,
            'trial_sites' => 0,
            'per_site_plans' => 0,
            'unique_visitors' => null,
            'counted_sites' => 0,
            'storage_mb' => 0.0,
            'bandwidth_gb' => 0.0,
        ];
        foreach ($rows as $row) {
            $summary['total_pence'] += $row['total_pence'];
            $summary['plan_pence'] += $row['plan_pence'];
            $summary['discount_pence'] += $row['discount_pence'];
            $summary['addons_pence'] += $row['addons_pence'];
            $summary['overage_pence'] += $row['overage_pence'];
            $summary['live_sites'] += $row['plan'] === 'live' ? 1 : 0;
            $summary['trial_sites'] += $row['plan'] === 'trial' ? 1 : 0;
            $summary['per_site_plans'] += $row['site']->usesPerSitePlan() ? 1 : 0;
            if ($row['unique_visitors'] !== null) {
                $summary['unique_visitors'] = (int) $summary['unique_visitors'] + $row['unique_visitors'];
                $summary['counted_sites']++;
            }
            $summary['storage_mb'] += (float) $row['storage_mb'];
            $summary['bandwidth_gb'] += $row['bandwidth_gb'];
        }
        $summary['storage_mb'] = round($summary['storage_mb'], 1);
        $summary['bandwidth_gb'] = round($summary['bandwidth_gb'], 2);

        return $summary;
    }

    /**
     * @param  array<int, array{visitors: int, page_views: int, measured_days: int}>|null  $traffic  Counted already for a whole list
     * @return SpendRow
     */
    public function siteRow(Site $site, ?array $traffic = null): array
    {
        $counted = ($traffic ?? $this->visitors->monthToDate([$site->id]))[$site->id] ?? null;
        $production = $site->productionEnvironment;
        $hasAllowance = ! $this->usage->isWithoutAllowances($site);
        $exempt = $site->isBillingExempt();
        $billable = in_array($site->billing_status, LivePlanSubscriptionService::BILLABLE_STATUSES, true);

        [$plan, $label, $tone] = match (true) {
            $exempt => ['included', 'No site charge', 'neutral'],
            $site->isServerBilled() => ['server', 'On your server', 'neutral'],
            $billable && $site->billing_status !== 'active' => ['live', 'Payment due', 'warning'],
            $billable => ['live', 'Live, per site', 'neutral'],
            $site->isInTrialPeriod() => ['trial', 'Per-site trial', 'purple'],
            default => ['free', 'Per-site trial ended', 'warning'],
        };

        $deal = $this->deals->effectiveFor($site);
        $listPence = $billable ? $this->billing->getSitePrice($site) : 0;
        $discountPence = $deal instanceof BillingDeal && ! $deal->isFree() ? $deal->discountPence($listPence) : 0;
        $planPence = $listPence - $discountPence;
        $addonsPence = $exempt ? 0 : (int) $site->storage_addon_blocks * config()->integer('lifna.storage.block_price_pence')
            + (int) $site->visitor_addon_blocks * config()->integer('lifna.visitors.block_price_pence')
            + ($site->meilisearch_enabled ? config()->integer('lifna.meilisearch.price_pence') : 0)
            + ($site->rabbitmq_enabled ? config()->integer('lifna.rabbitmq.price_pence') : 0);
        $cdn = $this->billing->getCdnBillingEstimate($site);
        $overagePence = $cdn['enabled'] ? $cdn['overage_pence'] : 0;
        $record = $site->currentUsage;

        return [
            'site' => $site,
            'deal' => $deal,
            'discount_pence' => $discountPence,
            'plan' => $plan,
            'plan_label' => $label,
            'plan_tone' => $tone,
            'plan_pence' => $planPence,
            'addons_pence' => $addonsPence,
            'overage_pence' => $overagePence,
            'total_pence' => $planPence + $addonsPence + $overagePence,
            'unique_visitors' => $counted['visitors'] ?? null,
            'measured_days' => $counted['measured_days'] ?? 0,
            'gone_live' => $production instanceof Environment && $production->hasGoneLive(),
            'visitor_allowance' => $hasAllowance ? $this->usage->visitorAllowance($site) : null,
            // A Drupal site always takes some room, so nothing at all means every measurement failed.
            'storage_mb' => $record instanceof UsageRecord && $record->db_size_bytes + $record->files_size_bytes > 0 ? round($this->usage->storageUsedMb($site), 1) : null,
            'storage_quota_mb' => $hasAllowance ? $this->usage->storageQuotaMb($site) : null,
            'bandwidth_gb' => $cdn['bandwidth_gb'],
        ];
    }

    /**
     * What each server adds to this month's invoice, with a server billed for part of the month counted for those days
     * only, and split evenly between the listed sites that have an environment on it. Shares are keyed by site id and
     * always add up to the server's cost.
     *
     * @param  Collection<int, Server>  $servers
     * @param  Collection<int, Site>  $sites
     * @return list<ServerCost>
     */
    public function serverCosts(Collection $servers, Collection $sites): array
    {
        $month = now()->toImmutable()->startOfMonth();
        $lines = [];
        foreach (User::whereIn('id', $servers->pluck('user_id')->filter()->unique())->get() as $payer) {
            foreach ($this->invoices->calculate($payer, $month)['lines'] as $line) {
                if (is_int($line['server_id']) && is_int($line['total_pence']) && is_string($line['starts_on'])) {
                    $lines[$line['server_id']][] = ['pence' => $line['total_pence'], 'from' => $line['starts_on']];
                }
            }
        }
        $hosted = Environment::query()->whereIn('site_id', $sites->modelKeys())->whereIn('server_id', $servers->modelKeys())->get(['site_id', 'server_id']);

        return array_values($servers->map(function (Server $server) use ($lines, $hosted, $sites, $month): array {
            $billed = $lines[$server->id] ?? [];
            // A server priced without a provider cost has no billing periods, so its monthly price is all there is to show.
            $pence = $billed !== [] || $server->isBillable() ? array_sum(array_column($billed, 'pence')) : (int) $server->monthly_price_pence;
            $from = $billed === [] ? null : min(array_column($billed, 'from'));
            $siteIds = $sites->filter(fn (Site $site): bool => $site->server_id === $server->id
                || $hosted->contains(fn (Environment $env): bool => $env->server_id === $server->id && $env->site_id === $site->id))
                ->map(fn (Site $site): int => $site->id)->values()->all();

            return [
                'server' => $server,
                'pence' => $pence,
                'full_month_pence' => $this->prices->pence($server) ?? (int) $server->monthly_price_pence,
                'billed_from' => $from !== null && $from > $month->toDateString() ? $from : null,
                'shares' => $this->split($pence, $siteIds),
            ];
        })->all());
    }

    /**
     * @param  array<int, int>  $siteIds
     * @return array<int, int>
     */
    private function split(int $pence, array $siteIds): array
    {
        $shares = [];
        $left = count($siteIds);
        foreach ($siteIds as $siteId) {
            $shares[$siteId] = intdiv($pence, $left--);
            $pence -= $shares[$siteId];
        }

        return $shares;
    }
}
