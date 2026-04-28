<?php

namespace App\Http\Controllers\Webhooks;

use App\Models\Site;
use App\Models\User;
use App\Notifications\PaymentFailedNotification;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Extends Cashier's WebhookController to flip our billing_status grace ladder
 * on invoice.payment_failed / invoice.payment_succeeded.
 */
class StripeWebhookController extends CashierController
{
    public function handleInvoicePaymentFailed(array $payload): Response
    {
        $stripeCustomer = $payload['data']['object']['customer'] ?? null;
        if ($user = User::where('stripe_id', $stripeCustomer)->first()) {
            Site::where('user_id', $user->id)
                ->where('billing_status', 'active')
                ->update([
                    'billing_status' => 'past_due',
                    'payment_failed_at' => now(),
                ]);

            $invoiceUrl = $payload['data']['object']['hosted_invoice_url'] ?? null;
            $amount = $payload['data']['object']['amount_due'] ?? null;
            $user->notify(new PaymentFailedNotification($amount, $invoiceUrl));
        }

        return $this->successMethod();
    }

    public function handleInvoicePaymentSucceeded(array $payload): Response
    {
        $stripeCustomer = $payload['data']['object']['customer'] ?? null;
        if ($user = User::where('stripe_id', $stripeCustomer)->first()) {
            Site::where('user_id', $user->id)
                ->whereIn('billing_status', ['past_due', 'restricted', 'suspended'])
                ->update([
                    'billing_status' => 'active',
                    'payment_failed_at' => null,
                ]);
        }

        return $this->successMethod();
    }
}
