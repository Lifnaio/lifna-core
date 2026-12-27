<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\BillingInterval;
use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\StripeCoupons;
use App\Services\Billing\Workspaces\BillingDetails;
use App\Services\Billing\Workspaces\PlanChangePreview;
use App\Services\Billing\Workspaces\StripeSubscriptionState;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceInvoice;
use App\Services\BillingDealResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Stands in for Stripe on a demo install, so every billing screen can be used without a card or a Stripe account.
 * Lifna's own subscription row is the only record, and nothing leaves the machine.
 */
class SimulatedSubscriptionGateway implements SubscriptionGateway
{
    public function __construct(private readonly PlanCatalogue $plans, private readonly BillingDealResolver $deals) {}

    #[\Override]
    public function checkoutUrl(Workspace $workspace, Plan $plan, User $by, int $trialDays, string $successUrl, string $cancelUrl, int $launchMonths = 0, BillingInterval $interval = BillingInterval::Month): string
    {
        return URL::temporarySignedRoute('demo.checkout', now()->addMinutes(31), ['workspace' => $workspace->id, 'plan' => $plan->key, 'trial' => $trialDays, 'launch' => $launchMonths, 'billing' => $interval->value]);
    }

    /** What Stripe would report once the customer has paid. */
    public function startPaid(Workspace $workspace, Plan $plan, int $trialDays = 0, int $launchMonths = 0, BillingInterval $interval = BillingInterval::Month): StripeSubscriptionState
    {
        $starts = $workspace->plan_starts_at?->isFuture() === true ? $workspace->plan_starts_at : ($trialDays > 0 ? now()->addDays($trialDays) : null);
        $workspace->update(['stripe_id' => $workspace->stripe_id ?? "cus_demo_{$workspace->id}"]);

        return new StripeSubscriptionState(
            id: 'sub_demo_' . $workspace->id . '_' . ($workspace->subscriptions()->count() + 1),
            customerId: (string) $workspace->stripe_id,
            status: $starts !== null ? 'trialing' : 'active',
            priceId: (string) $plan->stripePrice($interval),
            pricePence: $workspace->approved_price_pence ?? $plan->pence($interval),
            currency: $plan->currency,
            trialEndsAt: $starts,
            periodEndsAt: $starts ?? $interval->after(now()),
            cancelsAt: null,
            endedAt: null,
            cardBrand: 'visa',
            cardLastFour: '4242',
            launchMonths: $launchMonths,
            interval: $interval,
        );
    }

    /** What Stripe would report once an overdue invoice has been paid. */
    public function settle(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->state($subscription, ['status' => 'active']);
    }

    #[\Override]
    public function preview(WorkspaceSubscription $subscription, Plan $plan, BillingInterval $interval = BillingInterval::Month): PlanChangePreview
    {
        $renews = $subscription->current_period_ends_at ?? now()->addMonth();
        $share = $subscription->onTrial() ? 0.0 : max(0.0, min(1.0, now()->diffInSeconds($renews) / now()->diffInSeconds($subscription->billing_interval->after(now()))));
        $off = fn (?Plan $of): int => $subscription->onLaunchPrice() ? $of?->launchOffPence() ?? 0 : 0;
        $paid = $subscription->price_pence - $off($this->plans->find($subscription->plan_key));
        $net = match (true) {
            $interval === $subscription->billing_interval => (int) round(max(0, $plan->pence($interval) - $off($plan) - $paid) * $share),
            $subscription->onTrial() => 0,
            default => max(0, $plan->pence($interval) - (int) round($paid * $share)),
        };
        $tax = $this->plans->chargesVat() ? (int) round($net * 0.2) : 0;

        return new PlanChangePreview($net + $tax, $tax, $plan->currency, now()->getTimestamp());
    }

    #[\Override]
    public function changeNow(WorkspaceSubscription $subscription, Plan $plan, int $prorationDate, BillingInterval $interval = BillingInterval::Month): StripeSubscriptionState
    {
        $change = ['priceId' => (string) $plan->stripePrice($interval), 'pricePence' => $plan->pence($interval), 'interval' => $interval];
        if ($interval !== $subscription->billing_interval && ! $subscription->onTrial()) {
            $change['periodEndsAt'] = $interval->after(now());
        }

        return $this->state($subscription, $change);
    }

    #[\Override]
    public function changeAtRenewal(WorkspaceSubscription $subscription, string $stripePriceId): StripeSubscriptionState
    {
        $plan = $this->plans->findByStripePrice($stripePriceId);

        $interval = $plan?->intervalOf($stripePriceId) ?? $subscription->billing_interval;

        return $this->state($subscription, ['priceId' => $stripePriceId, 'pricePence' => $plan?->pence($interval) ?? $subscription->price_pence, 'interval' => $interval]);
    }

    #[\Override]
    public function applyDiscount(WorkspaceSubscription $subscription, ?BillingDeal $deal): ?string
    {
        return $deal instanceof BillingDeal ? StripeCoupons::idFor($deal, $subscription->billing_interval) : null;
    }

    #[\Override]
    public function applyLaunchPrices(WorkspaceSubscription $subscription, int $payments): void {}

    #[\Override]
    public function cancelAtPeriodEnd(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->state($subscription, ['cancelsAt' => $subscription->current_period_ends_at]);
    }

    #[\Override]
    public function resume(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->state($subscription, ['cancelsAt' => null]);
    }

    /** Time passes here as it would at Stripe: a period that is over renews, or ends when it was cancelled. */
    #[\Override]
    public function retrieve(string $subscriptionId): StripeSubscriptionState
    {
        $subscription = WorkspaceSubscription::where('stripe_subscription_id', $subscriptionId)->firstOrFail();
        $change = [];
        $next = $this->plans->find($subscription->next_plan_key);
        if ($next instanceof Plan) {
            $interval = $subscription->next_billing_interval ?? $subscription->billing_interval;
            $change = ['priceId' => (string) $next->stripePrice($interval), 'pricePence' => $next->pence($interval), 'interval' => $interval];
        }
        if ($subscription->cancels_at?->isPast()) {
            $change = ['status' => 'canceled', 'endedAt' => $subscription->cancels_at];
        } elseif ($subscription->ended_at === null && $subscription->current_period_ends_at?->isPast()) {
            $change['periodEndsAt'] = ($change['interval'] ?? $subscription->billing_interval)->after(
                $subscription->current_period_ends_at,
                (int) ceil($subscription->current_period_ends_at->diffInMonths(now()) / ($change['interval'] ?? $subscription->billing_interval)->months()),
            );
        }

        return $this->state($subscription, $change);
    }

    #[\Override]
    public function invoices(Workspace $workspace, int $limit = 12): array
    {
        $rows = [];
        foreach ($workspace->subscriptions()->whereNotNull('stripe_subscription_id')->latest('id')->get() as $subscription) {
            $label = $this->plans->find($subscription->plan_key)->label ?? 'Lifna';
            $unpaid = $subscription->past_due_since !== null;
            $end = $subscription->ended_at ?? now();
            for ($date = Carbon::instance($subscription->created_at ?? now()); $date->lte($end); $date = $subscription->billing_interval->after($date)) {
                $rows[] = [$date->copy(), $subscription, $label, $unpaid && $subscription->billing_interval->after($date)->gt($end)];
            }
        }
        usort($rows, fn (array $a, array $b): int => $b[0] <=> $a[0]);
        $total = count($rows);
        $deal = $this->deals->forWorkspace($workspace);
        $invoices = [];
        foreach (array_slice($rows, 0, $limit) as $index => [$date, $subscription, $label, $open]) {
            $launch = $subscription->launch_ends_at?->gt($date) ? $this->plans->find($subscription->plan_key)?->launchOffPence($subscription->billing_interval) ?? 0 : 0;
            $net = $subscription->price_pence - ($deal?->discountPence($subscription->price_pence, $subscription->billing_interval) ?? 0) - $launch;
            $tax = $this->plans->chargesVat() ? (int) round($net * 0.2) : 0;
            $invoices[] = new WorkspaceInvoice(
                number: sprintf('DEMO-%04d-%04d', $workspace->id, $total - $index),
                date: Carbon::instance($date),
                totalPence: $net + $tax,
                currency: $subscription->currency,
                status: $open ? 'open' : 'paid',
                url: $open ? $this->portalUrl($workspace, '') : null,
                description: "Lifna {$label}",
            );
        }

        return $invoices;
    }

    #[\Override]
    public function billingDetails(Workspace $workspace): ?BillingDetails
    {
        if ($workspace->stripe_id === null) {
            return null;
        }
        $saved = Cache::get("demo.billing-details.{$workspace->id}");
        $field = fn (string $key, string $example = ''): string => is_string($value = data_get($saved, $key)) ? $value : $example;

        return new BillingDetails(
            name: $field('name', $workspace->name()),
            email: $field('email', 'accounts@example.com'),
            line1: $field('line1', '1 Example Street'),
            line2: $field('line2'),
            city: $field('city', 'London'),
            state: $field('state'),
            postalCode: $field('postalCode', 'N1 1AA'),
            country: $field('country', 'GB'),
            taxNumber: $field('taxNumber'),
            paymentType: $workspace->pm_type,
            cardLastFour: $workspace->pm_last_four,
            cardExpires: $workspace->pm_last_four === null ? null : '12/2030',
        );
    }

    #[\Override]
    public function updateBillingDetails(Workspace $workspace, BillingDetails $details): void
    {
        Cache::put("demo.billing-details.{$workspace->id}", $details->invoiceFields(), now()->addDay());
    }

    /** Nobody should type a real card into a demo, so there is no form for one. */
    #[\Override]
    public function cardFormKey(): ?string
    {
        return null;
    }

    #[\Override]
    public function startCardChange(Workspace $workspace): string
    {
        throw new WorkspaceBillingException('Cards can’t be changed on a demo.');
    }

    #[\Override]
    public function finishCardChange(Workspace $workspace, string $setupId): bool
    {
        return false;
    }

    #[\Override]
    public function portalUrl(Workspace $workspace, string $returnUrl): string
    {
        return URL::temporarySignedRoute('demo.portal', now()->addMinutes(31), ['workspace' => $workspace->id]);
    }

    /** @param  array{status?: string, priceId?: string, pricePence?: int, interval?: BillingInterval, periodEndsAt?: Carbon, cancelsAt?: Carbon|null, endedAt?: Carbon}  $change */
    private function state(WorkspaceSubscription $subscription, array $change): StripeSubscriptionState
    {
        return new StripeSubscriptionState(
            id: (string) $subscription->stripe_subscription_id,
            customerId: (string) $subscription->workspace->stripe_id,
            status: $change['status'] ?? $subscription->status,
            priceId: $change['priceId'] ?? (string) $subscription->stripe_price_id,
            pricePence: $change['pricePence'] ?? $subscription->price_pence,
            currency: $subscription->currency,
            trialEndsAt: $subscription->trial_ends_at,
            periodEndsAt: $change['periodEndsAt'] ?? $subscription->current_period_ends_at,
            cancelsAt: array_key_exists('cancelsAt', $change) ? $change['cancelsAt'] : $subscription->cancels_at,
            endedAt: $change['endedAt'] ?? $subscription->ended_at,
            interval: $change['interval'] ?? $subscription->billing_interval,
        );
    }
}
