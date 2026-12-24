<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\ServerInvoice;
use Laravel\Cashier\Cashier;
use Stripe\StripeClient;

class ServerInvoiceSender
{
    public function __construct(private readonly StripeVatRate $vat) {}

    /**
     * Raises the invoice in Stripe, one item per server cost, fee and cover, with any VAT as Stripe's own tax
     * line, and charges the customer's saved card. Returns false while the customer has no Stripe account.
     */
    public function send(ServerInvoice $invoice): bool
    {
        if ($invoice->stripe_invoice_id !== null) {
            return true;
        }
        $customerId = $invoice->workspace_id !== null ? $invoice->workspace?->stripe_id : $invoice->user?->stripe_id;
        if ($customerId === null) {
            return false;
        }

        $stripe = $this->stripe();
        $month = $invoice->period_start->format('F Y');
        $stripeInvoice = $stripe->invoices->create([
            'customer' => $customerId,
            'collection_method' => 'charge_automatically',
            'pending_invoice_items_behavior' => 'exclude',
            ...$this->card($invoice, $customerId),
            ...(float) $invoice->vat_percent > 0 ? ['default_tax_rates' => [$this->vat->id((float) $invoice->vat_percent)]] : [],
            'description' => "Dedicated servers, {$month}",
            'metadata' => ['lifna_server_invoice_id' => (string) $invoice->id],
        ]);
        $stripeInvoiceId = $stripeInvoice->id ?? throw new \RuntimeException('Stripe returned an invoice without an id.');

        foreach ($invoice->lines as $line) {
            $period = $line->days_billed < $line->days_in_month
                ? " ({$line->starts_on->format('j M')}–{$line->ends_on->format('j M')}, {$line->days_billed} of {$line->days_in_month} days)"
                : '';
            $fee = $line->minimum_applied
                ? 'management fee (£' . number_format($line->management_minimum_pence / 100, 2) . ' minimum)'
                : 'management fee (' . rtrim(rtrim((string) $line->management_percent, '0'), '.') . '% of server cost)';
            $items = [
                [$line->cost_passed_through ? $line->server_cost_pence : 0, "{$line->server_name}: server{$period}"],
                [$line->management_fee_pence, "{$line->server_name}: {$fee}{$period}"],
                [$line->cover_pence, "{$line->server_name}: 24/7 cover and 99.9% uptime guarantee{$period}"],
            ];
            foreach ($items as [$amount, $description]) {
                if ($amount <= 0) {
                    continue;
                }
                $stripe->invoiceItems->create([
                    'customer' => $customerId,
                    'invoice' => $stripeInvoiceId,
                    'amount' => $amount,
                    'currency' => 'gbp',
                    'description' => $description,
                ]);
            }
        }

        $stripe->invoices->finalizeInvoice($stripeInvoiceId, ['auto_advance' => true]);
        $invoice->update(['stripe_invoice_id' => $stripeInvoiceId, 'status' => 'sent']);

        return true;
    }

    /**
     * Checkout saves the card on the plan's subscription, where an invoice of its own doesn't look. A default card on
     * the customer wins, because that is what the customer portal changes.
     *
     * @return array{default_payment_method?: string}
     */
    private function card(ServerInvoice $invoice, string $customerId): array
    {
        $subscriptionId = $invoice->workspace?->subscriptions()->whereNotNull('stripe_subscription_id')->latest('id')->value('stripe_subscription_id');
        if (! is_string($subscriptionId) || data_get($this->stripe()->customers->retrieve($customerId)->toArray(), 'invoice_settings.default_payment_method') !== null) {
            return [];
        }
        $card = $this->stripe()->subscriptions->retrieve($subscriptionId)->default_payment_method;
        $id = is_string($card) ? $card : $card?->id;

        return $id === null ? [] : ['default_payment_method' => $id];
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
