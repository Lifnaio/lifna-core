<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Works out which deal a site is billed under. Kept apart from BillingDealService so the
 * Live plan sync can read deals without depending on the service that changes them.
 */
class BillingDealResolver
{
    /**
     * The deal a site is billed under: its own, else its team's, else its owner's, else an approved agency discount.
     * The most specific one wins, so an admin can carve a single site out of a team-wide deal.
     */
    public function effectiveFor(Site $site): ?BillingDeal
    {
        return $this->mostSpecific($site, $this->activeDealsFor([$site]));
    }

    /**
     * The same answer for a whole list of sites, reading the deals once.
     *
     * @param  iterable<int, Site>  $sites
     * @return array<int, BillingDeal|null> keyed by site id
     */
    public function effectiveForMany(iterable $sites): array
    {
        $sites = collect($sites);
        $deals = $this->activeDealsFor($sites);
        $effective = [];
        foreach ($sites as $site) {
            $effective[$site->id] = $this->mostSpecific($site, $deals);
        }

        return $effective;
    }

    /**
     * @param  Collection<int, BillingDeal>  $deals
     */
    private function mostSpecific(Site $site, Collection $deals): ?BillingDeal
    {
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
     * @param  iterable<int, Site>  $sites
     * @return Collection<int, BillingDeal>
     */
    private function activeDealsFor(iterable $sites): Collection
    {
        $sites = collect($sites);
        $targets = array_filter([
            (new Site)->getMorphClass() => $sites->pluck('id')->filter()->unique()->all(),
            (new Team)->getMorphClass() => $sites->pluck('team_id')->filter()->unique()->all(),
            (new User)->getMorphClass() => $sites->pluck('user_id')->filter()->unique()->all(),
        ]);
        if ($targets === []) {
            return collect();
        }

        return BillingDeal::query()
            ->active()
            ->where(function ($query) use ($targets): void {
                foreach ($targets as $type => $ids) {
                    $query->orWhere(fn ($inner) => $inner->where('dealable_type', $type)->whereIn('dealable_id', $ids));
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
