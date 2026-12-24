<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Enums\TeamRole;
use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceBillingEvent;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\StripeCoupons;
use App\Services\BillingDealResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Starting, changing and ending a workspace's plan. Plans and prices always come from the catalogue, never the request. */
class WorkspaceSubscriptions
{
    /** Kept where the coupon's id goes, because the launch price is one coupon for each plan. */
    private const string LAUNCH = 'lifna_launch';

    public function __construct(
        private readonly PlanCatalogue $plans,
        private readonly SubscriptionGateway $gateway,
        private readonly WorkspaceBilling $billing,
        private readonly BillingDealResolver $deals,
    ) {}

    /** Why this workspace can't start a trial, or null when it can. */
    public function trialRefusal(Workspace $workspace, User $by): ?string
    {
        return match (true) {
            ! $this->plans->billingEnabled() || $this->plans->trialDays() === 0 => 'There is no trial at the moment.',
            ! $by->hasVerifiedEmail() => 'Confirm your email address first.',
            $workspace->moving_user_id !== null => 'This workspace is moving from a per-site plan.',
            $workspace->subscriptions()->exists() => 'This workspace has already had a plan or a trial.',
            DB::table('workspace_trials')->where('email_hash', $this->emailHash($by))->orWhere('workspace_id', $workspace->id)->exists() => 'You have already had a trial.',
            default => null,
        };
    }

    /**
     * How many payments at the launch price this workspace would get, or 0. It is for new customers: whoever has had a
     * paid plan in any workspace they own, agreed a price, or has a discount of their own pays the usual price.
     */
    public function launchMonths(Workspace $workspace): int
    {
        if ($workspace->moving_user_id !== null || $workspace->plan_starts_at !== null || $workspace->approved_price_pence !== null
            || $workspace->approved_stripe_price_id !== null || $this->deals->forWorkspace($workspace) instanceof BillingDeal) {
            return 0;
        }
        $owner = $this->owner($workspace);
        $hadPlan = WorkspaceSubscription::query()->whereNotNull('stripe_subscription_id')->whereNotIn('status', ['incomplete', 'incomplete_expired'])
            ->where(fn (Builder $query) => $query->where('workspace_id', $workspace->id)
                ->when($owner instanceof User, fn (Builder $query) => $query->orWhereHas('workspace', fn (Builder $workspaces) => $workspaces
                    ->where('user_id', $owner?->id)
                    ->orWhereHas('team.members', fn (Builder $members) => $members->whereKey($owner?->id)->where('role', TeamRole::Owner->value)))))
            ->exists();

        return $hadPlan ? 0 : $this->plans->launchMonths();
    }

    /** Starts a trial with no card. It ends by itself and nothing is charged. */
    public function startTrial(Workspace $workspace, Plan $plan, User $by): WorkspaceSubscription
    {
        $this->authorize($workspace, $by);
        if ($this->plans->trialNeedsCard()) {
            throw new WorkspaceBillingException('This trial needs a card. Continue to checkout.');
        }

        return DB::transaction(function () use ($workspace, $plan, $by): WorkspaceSubscription {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $refusal = $this->trialRefusal($workspace, $by);
            if ($refusal !== null || ! $plan->available) {
                throw new WorkspaceBillingException($refusal ?? "{$plan->label} is no longer sold.");
            }
            $this->claimTrial($workspace, $by);
            $subscription = $workspace->subscriptions()->create([
                'plan_key' => $plan->key, 'price_pence' => $plan->pricePence, 'currency' => $plan->currency, 'servers' => $plan->servers,
                'status' => 'trialing', 'trial_ends_at' => now()->addDays($this->plans->trialDays()),
            ]);
            $this->record($workspace, 'trial_started', "Started a {$this->plans->trialDays()}-day {$plan->label} trial", $by);

            return $subscription;
        });
    }

    /** Where to send the customer to pay. The plan starts when Stripe confirms it, not when they come back. */
    public function checkout(Workspace $workspace, Plan $plan, User $by, string $successUrl, string $cancelUrl): string
    {
        $this->authorize($workspace, $by);
        $this->assertSellable($plan);
        $current = $workspace->subscription();
        if ($current instanceof WorkspaceSubscription && $current->isPaid() && ! $current->hasEnded()) {
            throw new WorkspaceBillingException('This workspace already has a plan. Change it instead of starting another.');
        }
        $this->assertFits($workspace, $plan);
        $trialDays = $this->plans->trialNeedsCard() && $this->trialRefusal($workspace, $by) === null ? $this->plans->trialDays() : 0;

        if ($workspace->plan_starts_at?->isFuture() === true) {
            // Moving from the per-site plan: the first charge waits until the days already paid for are used.
            $trialDays = (int) ceil(now()->diffInDays($workspace->plan_starts_at));
        }

        return $this->gateway->checkoutUrl($workspace, $plan, $by, $trialDays, $successUrl, $cancelUrl, $plan->launchPence === null ? 0 : $this->launchMonths($workspace));
    }

    /** What moving up would cost today, or null for a move down, which costs nothing until renewal. */
    public function preview(Workspace $workspace, Plan $plan, User $by): ?PlanChangePreview
    {
        $subscription = $this->changeable($workspace, $plan, $by);

        return $this->isMoveUp($subscription, $plan) ? $this->gateway->preview($subscription, $plan) : null;
    }

    public function change(Workspace $workspace, Plan $plan, User $by, ?int $prorationDate = null): WorkspaceSubscription
    {
        $subscription = $this->changeable($workspace, $plan, $by);
        if ($this->isMoveUp($subscription, $plan)) {
            // Stripe is asked to charge what was shown, so a preview left open too long has to be shown again.
            if ($prorationDate === null || $prorationDate < now()->subMinutes(30)->getTimestamp() || $prorationDate > now()->addMinute()->getTimestamp()) {
                throw new WorkspaceBillingException('Check the amount again before you confirm: it changes during the day.');
            }
            $synced = $this->sync($this->gateway->changeNow($subscription, $plan, $prorationDate));
            $this->record($workspace, 'plan_changed', "Moved up to {$plan->label}", $by);

            return $synced;
        }

        $this->assertFits($workspace, $plan);
        $renewal = $subscription->current_period_ends_at ?? throw new WorkspaceBillingException('Stripe has not told us your renewal date yet. Try again in a minute.');
        // Written first: the webhook for this change can arrive before the call returns and must not apply it early.
        $subscription->update(['next_plan_key' => $plan->key, 'next_plan_at' => $renewal]);
        try {
            $state = $this->gateway->changeAtRenewal($subscription, (string) $plan->stripePriceId);
        } catch (\Throwable $e) {
            $subscription->update(['next_plan_key' => null, 'next_plan_at' => null]);
            throw $e;
        }
        $this->record($workspace, 'plan_change_booked', "Booked a move down to {$plan->label} on {$renewal->format('j M Y')}", $by);

        return $this->sync($state);
    }

    public function keepCurrentPlan(Workspace $workspace, User $by): WorkspaceSubscription
    {
        $this->authorize($workspace, $by);
        $subscription = $this->running($workspace);
        if ($subscription->next_plan_key === null) {
            return $subscription;
        }
        $state = $this->gateway->changeAtRenewal($subscription, (string) $subscription->stripe_price_id);
        $subscription->update(['next_plan_key' => null, 'next_plan_at' => null]);
        $this->record($workspace, 'plan_change_dropped', 'Kept the current plan', $by);

        return $this->sync($state);
    }

    public function cancel(Workspace $workspace, User $by): WorkspaceSubscription
    {
        if ($workspace->roleOf($by) !== TeamRole::Owner) {
            throw new AuthorizationException('Only an owner can cancel the plan.');
        }
        $subscription = $this->sync($this->gateway->cancelAtPeriodEnd($this->running($workspace)));
        $this->record($workspace, 'cancelled', 'Cancelled the plan' . ($subscription->cancels_at === null ? '' : ", which ends on {$subscription->cancels_at->format('j M Y')}"), $by);

        return $subscription;
    }

    public function resume(Workspace $workspace, User $by): WorkspaceSubscription
    {
        $this->authorize($workspace, $by);
        $subscription = $this->sync($this->gateway->resume($this->running($workspace)));
        $this->record($workspace, 'resumed', 'Kept the plan after cancelling', $by);

        return $subscription;
    }

    /**
     * Makes our copy match Stripe's. It takes the whole state each time, so events that arrive late, twice or out of
     * order all lead to the same place.
     */
    public function sync(StripeSubscriptionState $state): WorkspaceSubscription
    {
        $subscription = DB::transaction(function () use ($state): WorkspaceSubscription {
            $workspace = Workspace::where('stripe_id', $state->customerId)->lockForUpdate()->firstOrFail();
            $subscription = WorkspaceSubscription::where('stripe_subscription_id', $state->id)->first();
            if ($subscription instanceof WorkspaceSubscription && $subscription->workspace_id !== $workspace->id) {
                throw new \RuntimeException("Stripe subscription {$state->id} belongs to another workspace.");
            }
            $isNew = ! $subscription instanceof WorkspaceSubscription;
            $subscription ??= new WorkspaceSubscription(['workspace_id' => $workspace->id, 'stripe_subscription_id' => $state->id]);

            // Stripe already has the next price while a move down waits for renewal; the customer keeps what they paid for.
            $waiting = $subscription->next_plan_at?->isFuture() === true && ! $state->endedAt instanceof Carbon;
            if (! $waiting) {
                $this->applyPlan($workspace, $subscription, $state);
            }

            $overdue = in_array($state->status, ['past_due', 'unpaid'], true);
            $subscription->fill([
                'status' => $state->status,
                'trial_ends_at' => $state->trialEndsAt,
                'current_period_ends_at' => $state->periodEndsAt,
                'cancels_at' => $state->endedAt instanceof Carbon ? null : $state->cancelsAt,
                'ended_at' => $state->endedAt,
                'past_due_since' => $overdue ? ($subscription->past_due_since ?? now()) : null,
            ]);
            if ($isNew && $state->launchMonths > 0) {
                $subscription->launch_ends_at = ($state->trialEndsAt ?? now())->copy()->addMonthsNoOverflow($state->launchMonths);
            }
            $subscription->save();

            if ($isNew) {
                if ($state->status === 'trialing' && $workspace->moving_user_id === null) {
                    $this->claimTrial($workspace, $this->owner($workspace));
                }
                $this->closeTrial($workspace);
                $others = $workspace->subscriptions()->whereKeyNot($subscription->id)->whereNotNull('stripe_subscription_id')
                    ->whereNull('ended_at')->whereNotIn('status', ['incomplete', 'incomplete_expired'])->pluck('stripe_subscription_id');
                if ($others->isNotEmpty() && ! $state->endedAt instanceof Carbon) {
                    // Never cancelled here: a person has to look at which one the customer meant.
                    Log::critical('Workspace has two running subscriptions', ['workspace' => $workspace->id, 'new' => $state->id, 'others' => $others->all()]);
                    $this->record($workspace, 'needs_attention', 'Has two running subscriptions in Stripe', null, "duplicate:{$state->id}");
                }
            }
            if ($state->cardLastFour !== null) {
                $workspace->update(['pm_type' => $state->cardBrand, 'pm_last_four' => $state->cardLastFour]);
            }

            return $subscription;
        });

        // Outside the transaction because it asks Stripe to end the older plan. A failure is tried again on the next sync.
        $workspace = $subscription->workspace;
        if ($workspace->moving_user_id !== null && in_array($subscription->status, ['active', 'trialing'], true) && ! $subscription->hasEnded()) {
            app(OlderPlanMove::class)->finish($workspace);
        }
        // Checkout already carried the discount there was when it opened, which may have ended since.
        $this->syncDiscount($workspace, $subscription->wasRecentlyCreated && $this->deals->dealsOn($workspace)->exists());

        return $subscription;
    }

    /**
     * Makes the running subscription carry the discount the account has now. A failure is reported and tried again on
     * the next sync, so it never stops the change that led here.
     */
    public function syncDiscount(Workspace $workspace, bool $force = false): void
    {
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription || ! $subscription->isPaid() || $subscription->hasEnded()) {
            return;
        }
        $deal = $this->deals->forWorkspace($workspace);
        if (! $deal instanceof BillingDeal && $subscription->launch_ends_at !== null) {
            $this->syncLaunchPrices($subscription, $subscription->launch_ends_at);

            return;
        }
        if (! $force && $subscription->stripe_coupon_id === ($deal instanceof BillingDeal ? StripeCoupons::idFor($deal) : null)) {
            return;
        }
        try {
            // One discount at a time: the account's own takes the place of the launch price.
            $subscription->update(['stripe_coupon_id' => $this->gateway->applyDiscount($subscription, $deal), 'launch_ends_at' => null]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function syncLaunchPrices(WorkspaceSubscription $subscription, Carbon $endsAt): void
    {
        if ($subscription->stripe_coupon_id === self::LAUNCH) {
            return;
        }
        // The day off leaves out the payment made on the end date itself, which is the first at the full price.
        $payments = (int) floor(now()->diffInMonths($endsAt->copy()->subDay()));
        try {
            if ($payments > 0) {
                $this->gateway->applyLaunchPrices($subscription, $payments);
            }
            $subscription->update(['stripe_coupon_id' => self::LAUNCH]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Adds a line to the history. Returns false when this reference is already there. */
    public function record(Workspace $workspace, string $type, string $summary, ?User $by = null, ?string $reference = null): bool
    {
        $line = ['workspace_id' => $workspace->id, 'type' => $type, 'summary' => $summary, 'user_id' => $by?->id];
        if ($reference === null) {
            WorkspaceBillingEvent::create($line);

            return true;
        }

        return WorkspaceBillingEvent::firstOrCreate(['reference' => $reference], $line)->wasRecentlyCreated;
    }

    private function applyPlan(Workspace $workspace, WorkspaceSubscription $subscription, StripeSubscriptionState $state): void
    {
        $changed = $subscription->stripe_price_id !== $state->priceId;
        $plan = $this->plans->findByStripePrice($state->priceId);
        if (! $plan instanceof Plan && $state->priceId === $workspace->approved_stripe_price_id) {
            $plan = $this->plans->recommendedFor($workspace->approved_servers ?? 1) ?? $this->plans->largest();
        }
        if (! $plan instanceof Plan && ($subscription->plan_key ?? null) === null) {
            throw new \RuntimeException("Stripe price {$state->priceId} is not one of Lifna's plans.");
        }
        if ($plan instanceof Plan && ($changed || $subscription->plan_key !== $plan->key)) {
            $subscription->fill(['plan_key' => $plan->key, 'servers' => $plan->servers]);
        }
        $subscription->fill([
            'stripe_price_id' => $state->priceId, 'price_pence' => $state->pricePence, 'currency' => $state->currency,
            'next_plan_key' => null, 'next_plan_at' => null,
        ]);
    }

    private function closeTrial(Workspace $workspace): void
    {
        $workspace->subscriptions()->whereNull('stripe_subscription_id')->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    private function changeable(Workspace $workspace, Plan $plan, User $by): WorkspaceSubscription
    {
        $this->authorize($workspace, $by);
        $this->assertSellable($plan);
        $subscription = $this->running($workspace);
        if ($subscription->plan_key === $plan->key) {
            throw new WorkspaceBillingException("This workspace is already on {$plan->label}.");
        }
        if ($subscription->next_plan_key !== null) {
            throw new WorkspaceBillingException('A move down is already booked. Keep your current plan first, then choose another.');
        }
        if ($subscription->past_due_since !== null) {
            throw new WorkspaceBillingException('Pay the outstanding invoice before you change plan.');
        }

        return $subscription;
    }

    private function running(Workspace $workspace): WorkspaceSubscription
    {
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription || ! $subscription->isPaid() || $subscription->hasEnded()) {
            throw new WorkspaceBillingException('This workspace has no paid plan to change.');
        }

        return $subscription;
    }

    private function isMoveUp(WorkspaceSubscription $subscription, Plan $plan): bool
    {
        return $plan->servers > $subscription->servers || $plan->pricePence > $subscription->price_pence;
    }

    private function assertSellable(Plan $plan): void
    {
        if (! $this->plans->billingEnabled() || $this->plans->taxMode() === null || ! $plan->purchasable()) {
            throw new WorkspaceBillingException("{$plan->label} can't be bought yet.");
        }
    }

    private function assertFits(Workspace $workspace, Plan $plan): void
    {
        $extra = $this->billing->serversUsed($workspace) - ($workspace->approved_servers ?? $plan->servers);
        if ($extra > 0) {
            throw new WorkspaceBillingException("{$plan->label} covers {$plan->servers} " . str('server')->plural($plan->servers) . ". Remove {$extra} " . str('server')->plural($extra) . ' first. Lifna never removes one for you.', 'servers');
        }
    }

    private function authorize(Workspace $workspace, User $by): void
    {
        if (! in_array($workspace->roleOf($by), [TeamRole::Owner, TeamRole::Admin], true)) {
            throw new AuthorizationException('Only owners and admins can change the plan.');
        }
    }

    private function owner(Workspace $workspace): ?User
    {
        return $workspace->billingContacts()->first(fn (User $user): bool => $workspace->roleOf($user) === TeamRole::Owner);
    }

    private function claimTrial(Workspace $workspace, ?User $by): void
    {
        if (! $by instanceof User) {
            return;
        }
        // Stripe reports the same trial more than once, and a checkout opened before the first trial can still finish.
        DB::table('workspace_trials')->insertOrIgnore(['email_hash' => $this->emailHash($by), 'workspace_id' => $workspace->id, 'created_at' => now()]);
    }

    /** Ignores +labels, so one mailbox gets one trial. */
    private function emailHash(User $user): string
    {
        return hash_hmac('sha256', (string) preg_replace('/\+[^@]*@/', '@', mb_strtolower(trim($user->email))), config()->string('app.key'));
    }
}
