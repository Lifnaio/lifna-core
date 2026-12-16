<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\ServerInvoice;
use Laravel\Cashier\Cashier;
use Stripe\StripeClient;

class ServerInvoiceSender
{
    /**
     * Raises the invoice in Stripe, one item per server cost, fee and cover, with VAT as Stripe's own tax
     * line, and charges the customer's saved card. Returns false while the customer has no Stripe account.
     */
    public function send(ServerInvoice $invoice): bool
    {
        if ($invoice->stripe_invoice_id !== null) {
            return true;
        }
        $customerId = $invoice->user?->stripe_id;
        if ($customerId === null) {
            return false;
        }

        $stripe = $this->stripe();
        $month = $invoice->period_start->format('F Y');
        $stripeInvoice = $stripe->invoices->create([
            'customer' => $customerId,
            'collection_method' => 'charge_automatically',
            'pending_invoice_items_behavior' => 'exclude',
            'default_tax_rates' => [$this->vatRateId((float) $invoice->vat_percent)],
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

    private function vatRateId(float $percent): string
    {
        $stripe = $this->stripe();
        foreach ($stripe->taxRates->all(['active' => true, 'limit' => 100])->data as $rate) {
            if ($rate->display_name === 'VAT' && ! $rate->inclusive && abs((float) $rate->percentage - $percent) < 0.001) {
                return $rate->id;
            }
        }

        return $stripe->taxRates->create([
            'display_name' => 'VAT',
            'percentage' => $percent,
            'inclusive' => false,
            'country' => 'GB',
            'jurisdiction' => 'GB',
        ])->id;
    }

    private function stripe(): StripeClient
    {
        return app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe();
    }
}
