<?php

namespace App\Services;

use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\UsageRecord;
use Illuminate\Database\Eloquent\Collection;

/**
 * Monthly usage and estimated spend for a set of sites, using the same prices
 * the Live plan, add-on blocks, Meilisearch, RabbitMQ and CDN overage are billed at.
 *
 * @phpstan-type SpendRow array{site: Site, deal: ?BillingDeal, discount_pence: int, plan: string, plan_label: string, plan_tone: string, plan_pence: int, addons_pence: int, overage_pence: int, total_pence: int, unique_visitors: int, visitor_allowance: int, storage_mb: float, storage_quota_mb: int, bandwidth_gb: float}
 */
class WorkspaceSpendService
{
    public function __construct(
        private readonly BillingService $billing,
        private readonly UsageService $usage,
        private readonly BillingDealResolver $deals,
    ) {}

    /**
     * @param  Collection<int, Site>  $sites
     * @return array{rows: \Illuminate\Support\Collection<int, SpendRow>, total_pence: int, plan_pence: int, discount_pence: int, addons_pence: int, overage_pence: int, live_sites: int, trial_sites: int, unique_visitors: int, storage_mb: float, bandwidth_gb: float}
     */
    public function summarise(Collection $sites): array
    {
        $sites->loadMissing('currentUsage');
        $rows = $sites->toBase()->map(fn (Site $site): array => $this->siteRow($site))->sortByDesc('total_pence')->values();

        $summary = [
            'rows' => $rows,
            'total_pence' => 0,
            'plan_pence' => 0,
            'discount_pence' => 0,
            'addons_pence' => 0,
            'overage_pence' => 0,
            'live_sites' => 0,
            'trial_sites' => 0,
            'unique_visitors' => 0,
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
            $summary['unique_visitors'] += $row['unique_visitors'];
            $summary['storage_mb'] += $row['storage_mb'];
            $summary['bandwidth_gb'] += $row['bandwidth_gb'];
        }
        $summary['storage_mb'] = round($summary['storage_mb'], 1);
        $summary['bandwidth_gb'] = round($summary['bandwidth_gb'], 2);

        return $summary;
    }

    /**
     * @return SpendRow
     */
    public function siteRow(Site $site): array
    {
        $exempt = $site->isBillingExempt();
        $billable = in_array($site->billing_status, LivePlanSubscriptionService::BILLABLE_STATUSES, true);

        [$plan, $label, $tone] = match (true) {
            $exempt => ['included', 'Free plan', 'success'],
            $site->isServerBilled() => ['server', 'Server plan', 'neutral'],
            $billable && $site->billing_status !== 'active' => ['live', 'Payment due', 'warning'],
            $billable => ['live', 'Live', 'success'],
            $site->isInTrialPeriod() => ['trial', 'Trial', 'purple'],
            default => ['free', 'Free', 'neutral'],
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
            'unique_visitors' => $record instanceof UsageRecord ? (int) $record->unique_visitors : 0,
            'visitor_allowance' => $this->usage->visitorAllowance($site),
            'storage_mb' => round($this->usage->storageUsedMb($site), 1),
            'storage_quota_mb' => $this->usage->storageQuotaMb($site),
            'bandwidth_gb' => $cdn['bandwidth_gb'],
        ];
    }
}
