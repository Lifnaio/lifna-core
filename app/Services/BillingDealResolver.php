<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Works out which deal a site is billed under. Kept apart from BillingDealService so the
 * Live plan sync can read deals without depending on the service that changes them.
 */
class BillingDealResolver
{
    /**
     * The deal a site is billed under: its team's, else its owner's, else an approved agency discount. A deal on the
     * site itself, from before discounts belonged to accounts, still comes first until it ends or moves.
     */
    public function effectiveFor(Site $site): ?BillingDeal
    {
        $deals = $this->activeDealsFor($site);

        foreach ([Site::class => $site->id, Team::class => $site->team_id, User::class => $site->user_id] as $class => $id) {
            if ($id === null) {
                continue;
            }

            $deal = $deals->first(fn (BillingDeal $deal): bool => $deal->dealable_type === (new $class)->getMorphClass() && (int) $deal->dealable_id === (int) $id);
            if ($deal instanceof BillingDeal) {
                return $deal;
            }
        }

        return $this->agencyDiscount($site);
    }

    /** The discount on a workspace's own plan: the team's for a team, the customer's for their personal workspace. */
    public function forWorkspace(Workspace $workspace): ?BillingDeal
    {
        return $this->dealsOn($workspace)->active()->latest('id')->first();
    }

    /** @return Builder<BillingDeal> every deal the workspace's team or person has ever had */
    public function dealsOn(Workspace $workspace): Builder
    {
        return BillingDeal::query()
            ->where('dealable_type', $workspace->team_id !== null ? (new Team)->getMorphClass() : (new User)->getMorphClass())
            ->where('dealable_id', $workspace->team_id ?? $workspace->user_id);
    }

    /**
     * What comes off this site's Live plan price each month. Free deals count as zero here because
     * free sites are taken off the subscription altogether.
     */
    public function monthlyDiscountPence(Site $site, int $pricePence): int
    {
        $deal = $this->effectiveFor($site);

        return $deal instanceof BillingDeal && ! $deal->isFree() ? $deal->discountPence($pricePence) : 0;
    }

    /**
     * Every deal touching this person's sites, each with the sites it covers, for their billing page.
     *
     * @return Collection<int, array{deal: BillingDeal, sites: Collection<int, Site>}>
     */
    public function summaryFor(User $user): Collection
    {
        $userSites = Site::query()->whereBelongsTo($user)->with('agency')->orderBy('name')->get();
        $deals = [];
        $keys = [];

        foreach ($userSites as $site) {
            $deal = $this->effectiveFor($site);
            if (! $deal instanceof BillingDeal) {
                continue;
            }

            $key = $deal->exists ? 'deal-' . $deal->id : 'agency-' . $site->agency_id;
            $deals[$key] ??= $deal;
            $keys[$site->id] = $key;
        }

        return collect(array_keys($deals))->map(fn (string $key): array => [
            'deal' => $deals[$key],
            'sites' => $userSites->filter(fn (Site $site): bool => ($keys[$site->id] ?? null) === $key)->values()->toBase(),
        ]);
    }

    /**
     * @return Collection<int, BillingDeal>
     */
    private function activeDealsFor(Site $site): Collection
    {
        $targets = array_filter([
            (new Site)->getMorphClass() => $site->id,
            (new Team)->getMorphClass() => $site->team_id,
            (new User)->getMorphClass() => $site->user_id,
        ]);

        return BillingDeal::query()
            ->active()
            ->where(function ($query) use ($targets): void {
                foreach ($targets as $type => $id) {
                    $query->orWhere(fn ($inner) => $inner->where('dealable_type', $type)->where('dealable_id', $id));
                }
            })
            ->latest('id')
            ->get()
            ->toBase();
    }

    private function agencyDiscount(Site $site): ?BillingDeal
    {
        $agency = $site->agency_id !== null ? $site->agency : null;
        if (! $agency instanceof Agency || $agency->discount_status !== 'approved' || (float) $agency->discount_percent <= 0) {
            return null;
        }

        return new BillingDeal([
            'kind' => BillingDeal::KIND_PERCENT,
            'percent_off' => $agency->discount_percent,
            'reason' => 'Agency volume discount',
        ]);
    }
}
