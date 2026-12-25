<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\StripeCoupons;
use App\Services\Billing\StripeVatRate;
use App\Services\BillingDealResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;
use Stripe\Discount;
use Stripe\Exception\InvalidRequestException;
use Stripe\PaymentMethod;
use Stripe\StripeClient;
use Stripe\Subscription;

class StripeSubscriptionGateway implements SubscriptionGateway
{
    public function __construct(private readonly PlanCatalogue $plans, private readonly StripeVatRate $vat, private readonly BillingDealResolver $deals, private readonly StripeCoupons $coupons) {}

    #[\Override]
    public function checkoutUrl(Workspace $workspace, Plan $plan, User $by, int $trialDays, string $successUrl, string $cancelUrl, int $launchMonths = 0): string
    {
        $data = ['metadata' => ['lifna_workspace_id' => (string) $workspace->id]];
        if ($trialDays > 0) {
            $data['trial_period_days'] = $trialDays;
        }
        $session = [
            'mode' => 'subscription',
            'customer' => $this->customerId($workspace, $by),
            'line_items' => [['price' => $workspace->approved_stripe_price_id ?? $plan->stripePriceId, 'quantity' => 1]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'billing_address_collection' => 'required',
            'tax_id_collection' => ['enabled' => true],
            'customer_update' => ['name' => 'auto', 'address' => 'auto'],
            // An old tab must not start a second subscription days later.
            'expires_at' => now()->addMinutes(31)->getTimestamp(),
        ];
        $coupon = $this->coupons->forDeal($this->deals->forWorkspace($workspace));
        if ($coupon === null && $launchMonths > 0) {
            $coupon = $this->coupons->forLaunch($plan, $launchMonths);
            $data['metadata']['lifna_launch_months'] = (string) $launchMonths;
        }
        if ($coupon !== null) {
            $session['discounts'] = [['coupon' => $coupon]];
        }
        if ($this->plans->taxMode() === 'stripe_tax') {
            $session['automatic_tax'] = ['enabled' => true];
        } elseif ($this->plans->taxMode() === 'vat_rate') {
            $data['default_tax_rates'] = [$this->vat->id(FeeTerms::number('vat_percent'))];
        }

        $session['subscription_data'] = $data;

        try {
            $url = $this->stripe()->checkout->sessions->create($session)->url;
        } catch (InvalidRequestException $e) {
            // A customer saved under other keys (test mode, or another Stripe account) is unknown to these ones.
            if ($e->getStripeParam() !== 'customer' || $e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }
            $url = $this->stripe()->checkout->sessions->create([...$session, 'customer' => $this->replaceCustomer($workspace, $by)])->url;
        }

        return $url ?? throw new \RuntimeException('Stripe returned a checkout without an address.');
    }

    #[\Override]
    public function preview(WorkspaceSubscription $subscription, Plan $plan): PlanChangePreview
    {
        $current = $this->subscription($subscription);
        $at = now()->getTimestamp();
        $invoice = $this->stripe()->invoices->createPreview([
            'customer' => $this->id($current->customer),
            'subscription' => $current->id,
            'subscription_details' => [
                'items' => [['id' => $current->items->data[0]->id, 'price' => $plan->stripePriceId]],
                'proration_behavior' => 'always_invoice',
                'proration_date' => $at,
            ],
        ]);

        return new PlanChangePreview(max(0, (int) $invoice->amount_due), (int) ($invoice->tax ?? 0), strtoupper((string) $invoice->currency), $at);
    }

    #[\Override]
    public function changeNow(WorkspaceSubscription $subscription, Plan $plan, int $prorationDate): StripeSubscriptionState
    {
        $current = $this->subscription($subscription);

        // error_if_incomplete: a declined card leaves the old plan as it was instead of half way between the two.
        return $this->state($this->stripe()->subscriptions->update($current->id, [
            'items' => [['id' => $current->items->data[0]->id, 'price' => $plan->stripePriceId]],
            'proration_behavior' => 'always_invoice',
            'proration_date' => $prorationDate,
            'payment_behavior' => 'error_if_incomplete',
            'expand' => ['default_payment_method'],
        ]));
    }

    #[\Override]
    public function changeAtRenewal(WorkspaceSubscription $subscription, string $stripePriceId): StripeSubscriptionState
    {
        $current = $this->subscription($subscription);

        return $this->state($this->stripe()->subscriptions->update($current->id, [
            'items' => [['id' => $current->items->data[0]->id, 'price' => $stripePriceId]],
            'proration_behavior' => 'none',
            'expand' => ['default_payment_method'],
        ]));
    }

    #[\Override]
    public function applyDiscount(WorkspaceSubscription $subscription, ?BillingDeal $deal): ?string
    {
        $coupon = $this->coupons->forDeal($deal);
        $this->stripe()->subscriptions->update((string) $subscription->stripe_subscription_id, ['discounts' => $coupon !== null ? [['coupon' => $coupon]] : '']);

        return $coupon;
    }

    /** Checkout takes one coupon and each is tied to one plan, so the other plans' are added once it has finished. */
    #[\Override]
    public function applyLaunchPrices(WorkspaceSubscription $subscription, int $payments): void
    {
        $current = $this->stripe()->subscriptions->retrieve((string) $subscription->stripe_subscription_id, ['expand' => ['discounts']]);
        // Passed back by id: sending a coupon again would start its months again.
        $discounts = $coupons = [];
        foreach ($current->discounts as $discount) {
            if ($discount instanceof Discount) {
                $discounts[] = ['discount' => $discount->id];
                $coupons[] = $discount->coupon->id;
            }
        }
        $kept = count($discounts);
        foreach ($this->plans->onSale() as $plan) {
            if ($plan->launchPence === null) {
                continue;
            }
            if ($plan->stripePriceId === null) {
                continue;
            }
            if ($plan->stripePriceId === $subscription->stripe_price_id) {
                continue;
            }
            $coupon = $this->coupons->forLaunch($plan, $payments);
            if (! in_array($coupon, $coupons, true)) {
                $discounts[] = ['coupon' => $coupon];
            }
        }
        if (count($discounts) > $kept) {
            $this->stripe()->subscriptions->update($current->id, ['discounts' => $discounts]);
        }
    }

    #[\Override]
    public function cancelAtPeriodEnd(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->state($this->stripe()->subscriptions->update((string) $subscription->stripe_subscription_id, ['cancel_at_period_end' => true, 'expand' => ['default_payment_method']]));
    }

    #[\Override]
    public function resume(WorkspaceSubscription $subscription): StripeSubscriptionState
    {
        return $this->state($this->stripe()->subscriptions->update((string) $subscription->stripe_subscription_id, ['cancel_at_period_end' => false, 'expand' => ['default_payment_method']]));
    }

    #[\Override]
    public function retrieve(string $subscriptionId): StripeSubscriptionState
    {
        return $this->state($this->stripe()->subscriptions->retrieve($subscriptionId, ['expand' => ['default_payment_method']]));
    }

    #[\Override]
    public function invoices(Workspace $workspace, int $limit = 12): array
    {
        if ($workspace->stripe_id === null) {
            return [];
        }
        $rows = [];
        foreach ($this->stripe()->invoices->all(['customer' => $workspace->stripe_id, 'limit' => $limit])->data as $invoice) {
            if ($invoice->status === 'draft') {
                continue;
            }
            $rows[] = new WorkspaceInvoice(
                number: (string) ($invoice->number ?? $invoice->id),
                date: Carbon::createFromTimestamp((int) $invoice->created),
                totalPence: (int) $invoice->total,
                currency: strtoupper((string) $invoice->currency),
                status: (string) $invoice->status,
                url: $invoice->hosted_invoice_url ?? null,
                description: $invoice->subscription === null ? 'Servers billed through Lifna' : 'Lifna subscription',
            );
        }

        return $rows;
    }

    #[\Override]
    public function portalUrl(Workspace $workspace, string $returnUrl): string
    {
        if ($workspace->stripe_id === null) {
            throw new WorkspaceBillingException('Choose a plan first. You add your card and billing details on the way.');
        }

        return $this->stripe()->billingPortal->sessions->create(['customer' => $workspace->stripe_id, 'return_url' => $returnUrl])->url;
    }

    private function customerId(Workspace $workspace, User $by): string
    {
        if ($workspace->stripe_id !== null) {
            return $workspace->stripe_id;
        }

        return $this->createCustomer($workspace, $by);
    }

    private function replaceCustomer(Workspace $workspace, User $by): string
    {
        $unknown = (string) $workspace->stripe_id;
        // The old id is written down because it is the only way back if the wrong keys were in place.
        Log::warning('Stripe does not know a workspace\'s customer, so it gets a new one', ['workspace' => $workspace->id, 'customer' => $unknown]);
        $workspace->update(['pm_type' => null, 'pm_last_four' => null]);

        return $this->createCustomer($workspace, $by, $unknown);
    }

    private function createCustomer(Workspace $workspace, User $by, string $replaces = ''): string
    {
        $details = ['email' => $by->email, 'name' => $workspace->name(), 'metadata' => ['lifna_workspace_id' => (string) $workspace->id]];
        // The key makes two clicks at once share one customer. Stripe refuses a key reused with other details,
        // and answers a repeat with the first customer even after it was deleted, so the details and the customer being replaced are part of the key.
        $key = hash('sha256', (string) json_encode([$details, $replaces]));
        $customer = $this->stripe()->customers->create($details, ['idempotency_key' => "lifna-workspace-{$workspace->id}-by-{$by->id}-{$key}"]);
        $workspace->update(['stripe_id' => $customer->id]);

        return $customer->id;
    }

    private function subscription(WorkspaceSubscription $subscription): Subscription
    {
        return $this->stripe()->subscriptions->retrieve((string) $subscription->stripe_subscription_id);
    }

    private function state(Subscription $stripe): StripeSubscriptionState
    {
        $price = $stripe->items->data[0]->price;
        $months = $stripe->metadata['lifna_launch_months'] ?? null;
        $card = $stripe->default_payment_method instanceof PaymentMethod ? $stripe->default_payment_method->card?->toArray() ?? [] : [];

        return new StripeSubscriptionState(
            id: $stripe->id,
            customerId: $this->id($stripe->customer),
            status: $stripe->status,
            priceId: $price->id,
            pricePence: (int) $price->unit_amount,
            currency: strtoupper($price->currency),
            trialEndsAt: $this->time($stripe->trial_end),
            periodEndsAt: $this->time($stripe->current_period_end),
            cancelsAt: $stripe->cancel_at_period_end ? $this->time($stripe->current_period_end) : $this->time($stripe->cancel_at),
            endedAt: $this->time($stripe->ended_at),
            cardBrand: is_string($card['brand'] ?? null) ? $card['brand'] : null,
            cardLastFour: is_string($card['last4'] ?? null) ? $card['last4'] : null,
            launchMonths: is_numeric($months) ? (int) $months : 0,
        );
    }

    private function id(mixed $value): string
    {
        return is_string($value) ? $value : (is_object($value) && isset($value->id) && is_string($value->id) ? $value->id : '');
    }

    private function time(?int $timestamp): ?Carbon
    {
        return $timestamp === null ? null : Carbon::createFromTimestamp($timestamp);
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
