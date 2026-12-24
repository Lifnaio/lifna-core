<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;

/** The payment provider. Stripe in real use; a simulated one in tests and demos, which never leaves the machine. */
interface SubscriptionGateway
{
    /** The page where the customer enters a card and confirms. Nothing is charged until they do. */
    public function checkoutUrl(Workspace $workspace, Plan $plan, User $by, int $trialDays, string $successUrl, string $cancelUrl, int $launchMonths = 0): string;

    public function preview(WorkspaceSubscription $subscription, Plan $plan): PlanChangePreview;

    /** Changes the plan now and charges the difference for the rest of the period. */
    public function changeNow(WorkspaceSubscription $subscription, Plan $plan, int $prorationDate): StripeSubscriptionState;

    /** Sets the price of the next invoice and charges or refunds nothing today. */
    public function changeAtRenewal(WorkspaceSubscription $subscription, string $stripePriceId): StripeSubscriptionState;

    /** Takes the account's discount off every invoice from now on, or stops taking one off. Returns the coupon in use. */
    public function applyDiscount(WorkspaceSubscription $subscription, ?BillingDeal $deal): ?string;

    /** Keeps the launch price through a change of plan, for this many more payments. Safe to repeat. */
    public function applyLaunchPrices(WorkspaceSubscription $subscription, int $payments): void;

    public function cancelAtPeriodEnd(WorkspaceSubscription $subscription): StripeSubscriptionState;

    public function resume(WorkspaceSubscription $subscription): StripeSubscriptionState;

    public function retrieve(string $subscriptionId): StripeSubscriptionState;

    /**
     * The workspace's recent invoices, newest first: its plan, and its servers billed through Lifna.
     *
     * @return list<WorkspaceInvoice>
     */
    public function invoices(Workspace $workspace, int $limit = 12): array;

    /** The page where the customer changes card and billing details, pays an open invoice and downloads old ones. */
    public function portalUrl(Workspace $workspace, string $returnUrl): string;
}
