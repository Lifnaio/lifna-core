<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\BillingInterval;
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
use Illuminate\Support\Carbon;

/** Stands in for Stripe: holds each subscription's current state and lists the calls that would change it. */
class FakeSubscriptionGateway implements SubscriptionGateway
{
    /** @var array<string, array<string, mixed>> */
    public array $states = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var list<\App\Services\Billing\Workspaces\WorkspaceInvoice> */
    public array $invoices = [];

    public ?BillingDetails $details = null;

    public ?string $cardFormKey = 'pk_test_fake';

    public ?\Throwable $failure = null;

    /** @param array<string, mixed> $state */
    public function put(string $id, array $state): StripeSubscriptionState
    {
        $this->states[$id] = array_merge($this->states[$id] ?? [
            'customerId' => 'cus_ws', 'status' => 'active', 'priceId' => 'price_professional', 'pricePence' => 3500, 'currency' => 'GBP',
            'trialEndsAt' => null, 'periodEndsAt' => Carbon::now()->addMonth()->startOfSecond(), 'cancelsAt' => null, 'endedAt' => null,
        ], $state);

        return $this->retrieve($id);
    }

    public function checkoutUrl(Workspace $workspace, Plan $plan, User $by, int $trialDays, string $successUrl, string $cancelUrl, int $launchMonths = 0, BillingInterval $interval = BillingInterval::Month): string
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        $this->calls[] = "checkout:{$plan->key}:{$trialDays}" . ($launchMonths > 0 ? ":launch{$launchMonths}" : '') . ($interval === BillingInterval::Year ? ':year' : '');

        return 'https://checkout.stripe.com/test';
    }

    public function preview(WorkspaceSubscription $subscription, Plan $plan, BillingInterval $interval = BillingInterval::Month): PlanChangePreview
    {
        return new PlanChangePreview(2258, 0, 'GBP', Carbon::now()->getTimestamp());
    }

    public function changeNow(WorkspaceSubscription $subscription, Plan $plan, int $prorationDate, BillingInterval $interval = BillingInterval::Month): StripeSubscriptionState
    {
        return $this->change('now', $subscription, (string) $plan->stripePrice($interval), $plan->pence($interval), $interval);
    }

    public function changeAtRenewal(WorkspaceSubscription $subscription, string $stripePriceId): StripeSubscriptionState
    {
        $interval = app(PlanCatalogue::class)->findByStripePrice($stripePriceId)?->intervalOf($stripePriceId) ?? $subscription->billing_interval;
        if ($interval !== $subscription->billing_interval) {
            // Stripe keeps the running price until the schedule reaches the next one.
            $this->calls[] = "schedule:{$stripePriceId}";

            return $this->retrieve((string) $subscription->stripe_subscription_id);
        }

        return $this->change('renewal', $subscription, $stripePriceId, 1500, $interval);
    }

    public function applyDiscount(WorkspaceSubscription $subscription, ?BillingDeal $deal): ?string
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        $coupon = $deal instanceof BillingDeal ? StripeCoupons::idFor($deal, $subscription->billing_interval) : null;
        $this->calls[] = 'discount:' . ($coupon ?? 'none');

        return $coupon;
    }

    public function applyLaunchPrices(WorkspaceSubscription $subscription, int $payments): void
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        $this->calls[] = "launch:{$payments}";
    }

    public function cancelAtPeriodEnd(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        $id = (string) $subscription->stripe_subscription_id;

        return $this->put($id, ['cancelsAt' => $this->states[$id]['periodEndsAt']]);
    }

    public function resume(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->put((string) $subscription->stripe_subscription_id, ['cancelsAt' => null]);
    }

    public function retrieve(string $subscriptionId): StripeSubscriptionState
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        return new StripeSubscriptionState($subscriptionId, ...$this->states[$subscriptionId]);
    }

    /** @return list<\App\Services\Billing\Workspaces\WorkspaceInvoice> */
    public function invoices(Workspace $workspace, int $limit = 12): array
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        return $this->invoices;
    }

    public function billingDetails(Workspace $workspace): ?BillingDetails
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        return $this->details;
    }

    public function updateBillingDetails(Workspace $workspace, BillingDetails $details): void
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        $this->calls[] = 'details';
        $this->details = $details;
    }

    public function cardFormKey(): ?string
    {
        return $this->cardFormKey;
    }

    public function startCardChange(Workspace $workspace): string
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }

        return 'seti_1_secret_x';
    }

    public function finishCardChange(Workspace $workspace, string $setupId): bool
    {
        $this->calls[] = "card:{$setupId}";

        return $setupId === 'seti_1';
    }

    public function portalUrl(Workspace $workspace, string $returnUrl): string
    {
        return 'https://billing.stripe.com/test';
    }

    private function change(string $when, WorkspaceSubscription $subscription, string $priceId, int $pence, BillingInterval $interval): StripeSubscriptionState
    {
        if ($this->failure instanceof \Throwable) {
            throw $this->failure;
        }
        $this->calls[] = "{$when}:{$priceId}";

        return $this->put((string) $subscription->stripe_subscription_id, ['priceId' => $priceId, 'pricePence' => $pence, 'interval' => $interval]);
    }
}
