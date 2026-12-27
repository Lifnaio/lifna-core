<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Models\Workspace;
use App\Models\WorkspaceBillingEvent;
use App\Notifications\WorkspaceBillingNotification;
use Illuminate\Support\Facades\Notification;

/** Stripe events for workspace customers. Older per-site customers are left to Cashier. */
class WorkspaceWebhooks
{
    public function __construct(private readonly SubscriptionGateway $gateway, private readonly WorkspaceSubscriptions $subscriptions) {}

    /** @param  array<array-key, mixed>  $payload */
    public function workspaceFor(array $payload): ?Workspace
    {
        $type = data_get($payload, 'type');
        $customer = data_get($payload, is_string($type) && in_array($type, ['customer.updated', 'customer.deleted'], true) ? 'data.object.id' : 'data.object.customer');

        return is_string($customer) && $customer !== '' ? Workspace::where('stripe_id', $customer)->first() : null;
    }

    /**
     * An event only says that something changed; what it changed to is read from Stripe. The event is recorded last, so
     * a failure part way leaves it unrecorded and Stripe's retry does the work again.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function handle(Workspace $workspace, array $payload): void
    {
        $eventId = data_get($payload, 'id');
        $type = data_get($payload, 'type');
        if (! is_string($eventId) || ! is_string($type) || WorkspaceBillingEvent::where('reference', $eventId)->exists()) {
            return;
        }

        $subscriptionId = str_starts_with($type, 'customer.subscription.') ? data_get($payload, 'data.object.id') : data_get($payload, 'data.object.subscription');
        if (! is_string($subscriptionId) || $subscriptionId === '') {
            // Servers billed through Lifna are invoiced on their own, and never change the plan.
            $summary = data_get($payload, 'data.object.metadata.lifna_server_invoice_id') === null ? null : match ($type) {
                'invoice.payment_failed' => 'A payment for servers failed',
                'invoice.paid' => 'An invoice for servers was paid',
                default => null,
            };
            if ($summary !== null && $this->subscriptions->record($workspace, $type, $summary, null, $eventId) && $type === 'invoice.payment_failed') {
                Notification::send($workspace->billingContacts(), WorkspaceBillingNotification::serverPaymentFailed($workspace));
            }

            return;
        }
        $this->subscriptions->sync($this->gateway->retrieve($subscriptionId));

        $summary = match ($type) {
            'invoice.payment_failed' => 'A payment failed',
            'invoice.paid', 'invoice.payment_succeeded' => 'An invoice was paid',
            'customer.subscription.created' => 'The plan started in Stripe',
            'customer.subscription.deleted' => 'The plan ended',
            'customer.subscription.trial_will_end' => 'The trial is about to end',
            default => null,
        };
        if ($summary === null || ! $this->subscriptions->record($workspace, $type, $summary, null, $eventId)) {
            return;
        }
        if ($type === 'invoice.payment_failed') {
            Notification::send($workspace->billingContacts(), WorkspaceBillingNotification::paymentFailed($workspace));
        }
    }
}
