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
    public function billingDetails(Workspace $workspace): ?BillingDetails
    {
        if ($workspace->stripe_id === null) {
            return null;
        }
        $customer = $this->stripe()->customers->retrieve($workspace->stripe_id, ['expand' => ['invoice_settings.default_payment_method', 'tax_ids']])->toArray();
        $subscriptionId = $this->runningSubscriptionId($workspace);
        $method = $subscriptionId === null ? null : $this->stripe()->subscriptions->retrieve($subscriptionId, ['expand' => ['default_payment_method']])->default_payment_method;
        // A plan's own card comes before the customer's, as it does when Stripe charges it.
        $method = $method instanceof PaymentMethod ? $method->toArray() : data_get($customer, 'invoice_settings.default_payment_method');
        $month = data_get($method, 'card.exp_month');
        $year = data_get($method, 'card.exp_year');
        $text = fn (mixed $from, string $key): string => is_string($value = data_get($from, $key)) ? $value : '';

        return new BillingDetails(
            name: $text($customer, 'name'),
            email: $text($customer, 'email'),
            line1: $text($customer, 'address.line1'),
            line2: $text($customer, 'address.line2'),
            city: $text($customer, 'address.city'),
            state: $text($customer, 'address.state'),
            postalCode: $text($customer, 'address.postal_code'),
            country: $text($customer, 'address.country'),
            taxNumber: $text($customer, 'tax_ids.data.0.value'),
            paymentType: $text($method, 'card.brand') ?: $text($method, 'type') ?: null,
            cardLastFour: $text($method, 'card.last4') ?: null,
            cardExpires: is_int($month) && is_int($year) ? sprintf('%02d/%d', $month, $year) : null,
        );
    }

    #[\Override]
    public function updateBillingDetails(Workspace $workspace, BillingDetails $details): void
    {
        $customerId = $this->existingCustomer($workspace);
        $old = $this->stripe()->customers->allTaxIds($customerId, ['limit' => 1])->data[0] ?? null;
        $plain = fn (string $number): string => (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($number));
        $taxChanged = $plain($details->taxNumber) !== $plain((string) ($old->value ?? ''));

        // The new number goes on first: Stripe refuses one that is badly formed, and then nothing else has changed.
        if ($taxChanged && $details->taxNumber !== '') {
            $type = BillingCountries::taxType($details->country, $details->taxNumber)
                ?? throw new WorkspaceBillingException('We can’t add a tax number for this country yet. Leave it empty, or contact support.', 'tax_number');
            try {
                $this->stripe()->customers->createTaxId($customerId, ['type' => $type, 'value' => $details->taxNumber]);
            } catch (InvalidRequestException $e) {
                if ($e->getStripeCode() !== 'tax_id_invalid') {
                    throw $e;
                }
                throw new WorkspaceBillingException('That doesn’t look like a tax number for this country. Check it and try again.', 'tax_number');
            }
        }
        $this->stripe()->customers->update($customerId, [
            'name' => $details->name,
            'email' => $details->email,
            'address' => [
                'line1' => $details->line1, 'line2' => $details->line2, 'city' => $details->city,
                'state' => $details->state, 'postal_code' => $details->postalCode, 'country' => $details->country,
            ],
        ]);
        if ($taxChanged && $old !== null) {
            $this->stripe()->customers->deleteTaxId($customerId, $old->id);
        }
    }

    #[\Override]
    public function cardFormKey(): ?string
    {
        $key = config('cashier.key');
        $secret = config('cashier.secret');
        // Stripe refuses a card saved with a test key when the server uses a live one, and the other way round.
        $mode = fn (mixed $value): ?string => is_string($value) && preg_match('/^(?:pk|sk|rk)_(live|test)_/', $value, $found) === 1 ? $found[1] : null;

        return is_string($key) && str_starts_with($key, 'pk_') && $mode($key) !== null && $mode($key) === $mode($secret) ? $key : null;
    }

    #[\Override]
    public function startCardChange(Workspace $workspace): string
    {
        $setup = $this->stripe()->setupIntents->create([
            'customer' => $this->existingCustomer($workspace),
            'payment_method_types' => ['card'],
            'usage' => 'off_session',
        ]);

        return $setup->client_secret ?? throw new \RuntimeException('Stripe returned a card setup without a secret.');
    }

    #[\Override]
    public function finishCardChange(Workspace $workspace, string $setupId): bool
    {
        $customerId = $this->existingCustomer($workspace);
        $setup = $this->stripe()->setupIntents->retrieve($setupId, ['expand' => ['payment_method']]);
        $method = $setup->payment_method;
        if ($this->id($setup->customer) !== $customerId || $setup->status !== 'succeeded' || ! $method instanceof PaymentMethod) {
            return false;
        }

        // Servers are invoiced on their own and use the customer's card; the plan has one of its own.
        $this->stripe()->customers->update($customerId, ['invoice_settings' => ['default_payment_method' => $method->id]]);
        $subscriptionId = $this->runningSubscriptionId($workspace);
        if ($subscriptionId !== null) {
            $this->stripe()->subscriptions->update($subscriptionId, ['default_payment_method' => $method->id]);
        }
        $card = $method->card?->toArray() ?? [];
        $workspace->update(['pm_type' => $card['brand'] ?? $method->type, 'pm_last_four' => $card['last4'] ?? null]);

        return true;
    }

    #[\Override]
    public function portalUrl(Workspace $workspace, string $returnUrl): string
    {
        return $this->stripe()->billingPortal->sessions->create(['customer' => $this->existingCustomer($workspace), 'return_url' => $returnUrl])->url;
    }

    private function existingCustomer(Workspace $workspace): string
    {
        return $workspace->stripe_id ?? throw new WorkspaceBillingException('Choose a plan first. You add your card and billing details on the way.');
    }

    private function runningSubscriptionId(Workspace $workspace): ?string
    {
        $subscription = $workspace->subscription();

        return $subscription instanceof WorkspaceSubscription && ! $subscription->hasEnded() ? $subscription->stripe_subscription_id : null;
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
        $method = $stripe->default_payment_method instanceof PaymentMethod ? $stripe->default_payment_method : null;
        $card = $method?->card?->toArray() ?? [];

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
            // Link and other wallets have no card number, only a type.
            cardBrand: is_string($card['brand'] ?? null) ? $card['brand'] : $method?->type,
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
