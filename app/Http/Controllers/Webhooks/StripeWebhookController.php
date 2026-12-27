<?php

namespace App\Http\Controllers\Webhooks;

use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\PaymentFailedNotification;
use App\Services\Billing\Workspaces\WorkspaceWebhooks;
use Illuminate\Http\Request;
use Laravel\Cashier\Http\Controllers\WebhookController as CashierController;
use Symfony\Component\HttpFoundation\Response;

/**
 * Extends Cashier's WebhookController to flip our billing_status grace ladder
 * on invoice.payment_failed / invoice.payment_succeeded.
 */
class StripeWebhookController extends CashierController
{
    /**
     * Workspace customers never reach Cashier, which would record their plan as the person's own per-site subscription.
     */
    #[\Override]
    public function handleWebhook(Request $request): Response
    {
        // Cashier skips the signature check when no secret is set, and anyone could then post billing events.
        abort_if(app()->isProduction() && blank(config('cashier.webhook.secret')), 403, 'Webhook signing is not set up.');

        /** @var mixed $payload */
        $payload = json_decode($request->getContent(), true);
        $webhooks = app(WorkspaceWebhooks::class);
        $workspace = is_array($payload) ? $webhooks->workspaceFor($payload) : null;
        if (! is_array($payload) || ! $workspace instanceof Workspace) {
            return parent::handleWebhook($request);
        }
        // Cashier skips the signature check when no secret is set. Plans must never change on an unsigned request.
        abort_unless(filled(config('cashier.webhook.secret')), 403, 'Webhook signing is not set up.');
        $webhooks->handle($workspace, $payload);

        return $this->successMethod();
    }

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
