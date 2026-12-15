<?php

namespace App\Services;

use App\Models\User;
use Laravel\Cashier\Cashier;
use Stripe\StripeClient;

class WorkspaceBillingService
{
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
        $stripe = $this->stripe();

        if (! $user->hasStripeId()) {
            $customer = $stripe->customers->create(['email' => $user->email, 'name' => $user->name]);
            $user->forceFill(['stripe_id' => $customer->id])->save();
        }

        return $stripe->billingPortal->sessions->create([
            'customer' => $user->stripe_id,
            'return_url' => $returnUrl,
        ])->url;
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
