<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BillingDealService
{
    public function __construct(
        private readonly BillingDealResolver $resolver,
        private readonly BillingExemptionService $exemptions,
        private readonly LivePlanSubscriptionService $livePlan,
        private readonly PlanCatalogue $plans,
        private readonly WorkspaceSubscriptions $subscriptions,
    ) {}

    /**
     * @param  array{kind: string, percent_off?: float|int|string|null, amount_off_pence?: int|null, reason: string, ends_at?: \DateTimeInterface|null}  $terms
     */
    public function give(User|Team $target, array $terms, User $admin): BillingDeal
    {
        $deal = DB::transaction(function () use ($target, $terms, $admin): BillingDeal {
            // One live deal per target: a new one replaces the old, which stays in the history.
            $this->activeQuery($target)->update(['ended_at' => now(), 'ended_by_id' => $admin->id]);

            $deal = new BillingDeal([
                'kind' => $terms['kind'],
                'percent_off' => $terms['kind'] === BillingDeal::KIND_PERCENT ? $terms['percent_off'] ?? null : null,
                'amount_off_pence' => $terms['kind'] === BillingDeal::KIND_FIXED ? $terms['amount_off_pence'] ?? null : null,
                'reason' => $terms['reason'],
                'ends_at' => $terms['ends_at'] ?? null,
                'created_by_id' => $admin->id,
            ]);
            $deal->dealable()->associate($target);
            $deal->save();

            return $deal;
        });

        $this->applyTo($target);

        return $deal;
    }

    /**
     * Turns a deal on one site, from before discounts belonged to accounts, into the same deal on the team or person who
     * owns the site. Their other sites with the same terms come along, so none is left holding a deal of its own.
     */
    public function moveToAccount(BillingDeal $deal, User $admin): BillingDeal
    {
        $site = $deal->dealable;
        if (! $site instanceof Site || ! $deal->isActive()) {
            throw new InvalidArgumentException('Only a running deal on a site can move to its account.');
        }
        $account = $site->team ?? $site->user;
        if (! $account instanceof Team && ! $account instanceof User) {
            throw new InvalidArgumentException("{$site->name} has no owner to give the deal to.");
        }
        $existing = $this->activeDealOn($account);
        if ($existing instanceof BillingDeal) {
            throw new InvalidArgumentException("{$existing->targetName()} already has {$existing->label()}. End one of the two first.");
        }

        // The account's deal is in place before the site's ends, so no site is ever without one in between.
        $moved = $this->give($account, [
            'kind' => $deal->kind,
            'percent_off' => $deal->percent_off,
            'amount_off_pence' => $deal->amount_off_pence,
            'reason' => $deal->reason,
            'ends_at' => $deal->ends_at,
        ], $admin);
        $siteIds = $this->sitesCoveredBy($account)->where('team_id', $site->team_id)->pluck('id')->push($site->id)->unique();
        BillingDeal::query()->active()
            ->where('dealable_type', $deal->dealable_type)->whereIn('dealable_id', $siteIds)
            ->where('kind', $deal->kind)->where('percent_off', $deal->percent_off)->where('amount_off_pence', $deal->amount_off_pence)
            ->where('ends_at', $deal->ends_at)
            ->update(['ended_at' => now(), 'ended_by_id' => $admin->id]);

        return $moved;
    }

    public function end(BillingDeal $deal, ?User $admin): void
    {
        if ($deal->ended_at !== null) {
            return;
        }

        $deal->update(['ended_at' => now(), 'ended_by_id' => $admin?->id]);

        $target = $deal->dealable;
        if ($target instanceof User || $target instanceof Team || $target instanceof Site) {
            $this->applyTo($target);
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
                $this->applyTo($target);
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
            // On workspace plans the discount is on the plan, and a site on its owner's server has no price of its own.
            if ($site->billing_status === 'server' && $this->plans->billingEnabled()) {
                continue;
            }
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

    private function applyTo(User|Team|Site $target): void
    {
        $this->apply($this->sitesCoveredBy($target));
        $workspace = match (true) {
            $target instanceof Team => Workspace::where('team_id', $target->id)->first(),
            $target instanceof User => Workspace::where('user_id', $target->id)->first(),
            default => null,
        };
        if ($workspace instanceof Workspace) {
            $this->subscriptions->syncDiscount($workspace);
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
