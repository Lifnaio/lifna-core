<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * Monthly usage and estimated spend for a set of sites, using the same prices
 * the Live plan, add-on blocks, Meilisearch and CDN overage are billed at.
 */
class WorkspaceSpendService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly UsageService $usage,
    ) {}

    /**
     * @param  Collection<int, Site>  $sites
     * @return array{rows: Collection<int, array<string, mixed>>, total_pence: int, plan_pence: int, addons_pence: int, overage_pence: int, live_sites: int, trial_sites: int, unique_visitors: int, storage_mb: float, bandwidth_gb: float}
     */
    public function summarise(Collection $sites): array
    {
        $sites->loadMissing('currentUsage');
        $rows = $sites->map(fn (Site $site): array => $this->siteRow($site))->sortByDesc('total_pence')->values();

        return [
            'rows' => $rows,
            'total_pence' => (int) $rows->sum('total_pence'),
            'plan_pence' => (int) $rows->sum('plan_pence'),
            'addons_pence' => (int) $rows->sum('addons_pence'),
            'overage_pence' => (int) $rows->sum('overage_pence'),
            'live_sites' => $rows->where('plan', 'live')->count(),
            'trial_sites' => $rows->where('plan', 'trial')->count(),
            'unique_visitors' => (int) $rows->sum('unique_visitors'),
            'storage_mb' => round((float) $rows->sum('storage_mb'), 1),
            'bandwidth_gb' => round((float) $rows->sum('bandwidth_gb'), 2),
        ];
    }

    /**
     * @return array{site: Site, plan: string, plan_label: string, plan_tone: string, plan_pence: int, addons_pence: int, overage_pence: int, total_pence: int, unique_visitors: int, visitor_allowance: int, storage_mb: float, storage_quota_mb: int, bandwidth_gb: float}
     */
    public function siteRow(Site $site): array
    {
        $exempt = $site->isBillingExempt();
        $billable = in_array($site->billing_status, LivePlanSubscriptionService::BILLABLE_STATUSES, true);

        [$plan, $label, $tone] = match (true) {
            $exempt => ['included', 'Included', 'neutral'],
            $billable && $site->billing_status !== 'active' => ['live', 'Payment due', 'warning'],
            $billable => ['live', 'Live', 'success'],
            $site->isInTrialPeriod() => ['trial', 'Trial', 'purple'],
            default => ['free', 'Free', 'neutral'],
        };

        $planPence = $billable ? $this->billing->getSitePrice($site) : 0;
        $addonsPence = $exempt ? 0 : (int) $site->storage_addon_blocks * config()->integer('lifna.storage.block_price_pence')
            + (int) $site->visitor_addon_blocks * config()->integer('lifna.visitors.block_price_pence')
            + ($site->meilisearch_enabled ? config()->integer('lifna.meilisearch.price_pence') : 0);
        $cdn = $this->billing->getCdnBillingEstimate($site);
        $overagePence = $cdn['enabled'] ? $cdn['overage_pence'] : 0;

        return [
            'site' => $site,
            'plan' => $plan,
            'plan_label' => $label,
            'plan_tone' => $tone,
            'plan_pence' => $planPence,
            'addons_pence' => $addonsPence,
            'overage_pence' => $overagePence,
            'total_pence' => $planPence + $addonsPence + $overagePence,
            'unique_visitors' => (int) ($site->currentUsage?->unique_visitors ?? 0),
            'visitor_allowance' => $this->usage->visitorAllowance($site),
            'storage_mb' => round($this->usage->storageUsedMb($site), 1),
            'storage_quota_mb' => $this->usage->storageQuotaMb($site),
            'bandwidth_gb' => $cdn['bandwidth_gb'],
        ];
    }
}
