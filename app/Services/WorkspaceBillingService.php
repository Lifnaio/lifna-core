<?php

namespace App\Services;

use App\Models\User;
use Laravel\Cashier\Cashier;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

class WorkspaceBillingService
{
    public const string PORTAL_ORIGIN = 'https://billing.stripe.com';

    public const string CHECKOUT_ORIGIN = 'https://checkout.stripe.com';

    /**
     * The person's recent Stripe invoices, newest first. Null when Stripe could not be reached,
     * so the page can say so instead of claiming there are none.
     *
     * @return list<array{number: string, date: \Illuminate\Support\Carbon, total_pence: int, currency: string, status: string, url: ?string}>|null
     */
    public function invoices(User $user, int $limit = 12): ?array
    {
        if (! $user->hasStripeId()) {
            return [];
        }

        try {
            $invoices = $this->stripe()->invoices->all(['customer' => $user->stripe_id, 'limit' => $limit]);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        $rows = [];
        foreach ($invoices->data as $invoice) {
            $rows[] = [
                'number' => (string) ($invoice->number ?? $invoice->id),
                'date' => now()->setTimestamp((int) $invoice->created),
                'total_pence' => (int) $invoice->total,
                'currency' => strtoupper((string) $invoice->currency),
                'status' => (string) $invoice->status,
                'url' => $invoice->hosted_invoice_url ?? null,
            ];
        }

        return $rows;
    }

    /**
     * A Stripe customer portal session where the person adds a card, changes it, and downloads invoices.
     */
    public function portalUrl(User $user, string $returnUrl): string
    {
        return $this->withCustomer($user, fn (): string => $this->createPortalSession($user, $returnUrl));
    }

    /**
     * A Stripe Checkout page in setup mode, where the person saves a card without being charged.
     * Stripe swaps {CHECKOUT_SESSION_ID} in the success URL for the session id.
     */
    public function cardSetupUrl(User $user, string $successUrl, string $cancelUrl): string
    {
        return $this->withCustomer($user, fn (): string => (string) $this->stripe()->checkout->sessions->create([
            'mode' => 'setup',
            'customer' => $user->stripe_id,
            'payment_method_types' => ['card'],
            'success_url' => $successUrl . (str_contains($successUrl, '?') ? '&' : '?') . 'session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $cancelUrl,
            // Stripe's Managed Payments, on by default for new accounts, rejects setup mode.
            'managed_payments' => ['enabled' => false],
        ])->url);
    }

    /**
     * Makes the card saved in a finished setup Checkout session the person's default, so Cashier can bill it.
     * Returns false when the session is not theirs or the card was not saved.
     */
    public function saveCardFromCheckout(User $user, string $sessionId): bool
    {
        $customerId = $user->stripe_id;
        if (! is_string($customerId) || $customerId === '') {
            return false;
        }

        $session = $this->stripe()->checkout->sessions->retrieve($sessionId, ['expand' => ['setup_intent.payment_method']]);
        $paymentMethod = $session->setup_intent->payment_method ?? null;

        if ($session->customer !== $customerId || $session->status !== 'complete' || ! is_object($paymentMethod)) {
            return false;
        }

        $this->stripe()->customers->update($customerId, [
            'invoice_settings' => ['default_payment_method' => $paymentMethod->id],
        ]);

        $user->forceFill([
            'pm_type' => $paymentMethod->card->brand ?? $paymentMethod->type,
            'pm_last_four' => $paymentMethod->card->last4 ?? null,
        ])->save();

        return true;
    }

    /**
     * Brings the saved card in line with the person's default one in Stripe. Cards are added and removed in Stripe's
     * portal, and Lifna only hears of it if its webhook is sent customer.updated.
     */
    public function refreshCard(User $user): void
    {
        if (! $user->hasStripeId()) {
            return;
        }

        try {
            $customer = $this->stripe()->customers->retrieve((string) $user->stripe_id, ['expand' => ['invoice_settings.default_payment_method']]);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        $card = $customer->invoice_settings->default_payment_method ?? null;
        $user->forceFill([
            'pm_type' => $card->card->brand ?? $card->type ?? null,
            'pm_last_four' => $card->card->last4 ?? null,
        ])->save();
    }

    public function portalErrorMessage(\Throwable $e): string
    {
        if (! $e instanceof ApiErrorException) {
            return 'We could not open the billing portal just now. Please try again in a minute.';
        }

        if (str_contains($e->getMessage(), 'configuration')) {
            return 'Card payments are not fully set up yet: the Stripe customer portal has not been activated. Please contact support.';
        }

        return 'Stripe could not open the billing portal: ' . $e->getMessage();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function withCustomer(User $user, callable $call): mixed
    {
        if (! $user->hasStripeId()) {
            $this->createCustomer($user);
        }

        try {
            return $call();
        } catch (InvalidRequestException $e) {
            // A customer id saved under other keys (test mode, or another Stripe account) is unknown to these ones.
            if ($e->getStripeParam() !== 'customer' || $e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }

            $this->createCustomer($user);

            return $call();
        }
    }

    private function createCustomer(User $user): void
    {
        $customer = $this->stripe()->customers->create(['email' => $user->email, 'name' => $user->name]);
        $user->forceFill(['stripe_id' => $customer->id])->save();
    }

    private function createPortalSession(User $user, string $returnUrl): string
    {
        return $this->stripe()->billingPortal->sessions->create([
            'customer' => $user->stripe_id,
            'return_url' => $returnUrl,
        ])->url;
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
