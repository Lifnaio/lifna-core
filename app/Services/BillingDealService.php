<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BillingDealService
{
    public function __construct(
        private readonly BillingDealResolver $resolver,
        private readonly BillingExemptionService $exemptions,
        private readonly LivePlanSubscriptionService $livePlan,
    ) {}

    /**
     * @param  array{kind: string, percent_off?: float|int|string|null, amount_off_pence?: int|null, price_pence?: int|null, reason: string, ends_at?: \DateTimeInterface|null}  $terms
     */
    public function give(User|Team|Site $target, array $terms, User $admin): BillingDeal
    {
        $deal = DB::transaction(function () use ($target, $terms, $admin): BillingDeal {
            // One live deal per target: a new one replaces the old, which stays in the history.
            $this->activeQuery($target)->update(['ended_at' => now(), 'ended_by_id' => $admin->id]);

            $deal = new BillingDeal([
                'kind' => $terms['kind'],
                'percent_off' => $terms['kind'] === BillingDeal::KIND_PERCENT ? $terms['percent_off'] ?? null : null,
                'amount_off_pence' => $terms['kind'] === BillingDeal::KIND_FIXED ? $terms['amount_off_pence'] ?? null : null,
                'price_pence' => $terms['kind'] === BillingDeal::KIND_PRICE ? $terms['price_pence'] ?? null : null,
                'reason' => $terms['reason'],
                'ends_at' => $terms['ends_at'] ?? null,
                'created_by_id' => $admin->id,
            ]);
            $deal->dealable()->associate($target);
            $deal->save();

            return $deal;
        });

        $this->apply($this->sitesCoveredBy($target));

        return $deal;
    }

    public function end(BillingDeal $deal, ?User $admin): void
    {
        if ($deal->ended_at !== null) {
            return;
        }

        $deal->update(['ended_at' => now(), 'ended_by_id' => $admin?->id]);

        $target = $deal->dealable;
        if ($target instanceof User || $target instanceof Team || $target instanceof Site) {
            $this->apply($this->sitesCoveredBy($target));
        }
    }

    public function activeDealOn(User|Team|Site $target): ?BillingDeal
    {
        return $this->activeQuery($target)->latest('id')->first();
    }

    /**
     * Closes deals whose end date has passed and moves their sites back to standard billing.
     * Returns how many ended.
     */
    public function expireDue(): int
    {
        $due = BillingDeal::query()->whereNull('ended_at')->whereNotNull('ends_at')->where('ends_at', '<=', now())->get();

        foreach ($due as $deal) {
            $deal->update(['ended_at' => $deal->ends_at]);

            $target = $deal->dealable;
            if ($target instanceof User || $target instanceof Team || $target instanceof Site) {
                $this->apply($this->sitesCoveredBy($target));
            }
        }

        return $due->count();
    }

    /**
     * Brings each site's free status and each owner's Stripe discount in line with the deals that now apply.
     *
     * @param  iterable<Site>  $sites
     */
    public function apply(iterable $sites): void
    {
        $owners = [];

        foreach ($sites as $site) {
            $free = $this->resolver->effectiveFor($site)?->isFree() ?? false;
            if ($free !== $site->isBillingExempt()) {
                $this->exemptions->set($site, $free);
            }

            if ($site->user instanceof User) {
                $owners[$site->user->id] = $site->user;
            }
        }

        foreach ($owners as $owner) {
            $this->livePlan->syncQuietly($owner->fresh());
        }
    }

    /**
     * @return Collection<int, Site>
     */
    public function sitesCoveredBy(User|Team|Site $target): Collection
    {
        return match (true) {
            $target instanceof Site => collect([$target]),
            default => $target->sites()->with('user')->get()->toBase(),
        };
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<BillingDeal>
     */
    private function activeQuery(Model $target): \Illuminate\Database\Eloquent\Builder
    {
        return BillingDeal::query()->active()
            ->where('dealable_type', $target->getMorphClass())
            ->where('dealable_id', $target->getKey());
    }
}
