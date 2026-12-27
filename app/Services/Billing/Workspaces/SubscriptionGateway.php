<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Enums\BillingInterval;
use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;

/** The payment provider. Stripe in real use; a simulated one in tests and demos, which never leaves the machine. */
interface SubscriptionGateway
{
    /** The page where the customer enters a card and confirms. Nothing is charged until they do. */
    public function checkoutUrl(Workspace $workspace, Plan $plan, User $by, int $trialDays, string $successUrl, string $cancelUrl, int $launchMonths = 0, BillingInterval $interval = BillingInterval::Month): string;

    public function preview(WorkspaceSubscription $subscription, Plan $plan, BillingInterval $interval = BillingInterval::Month): PlanChangePreview;

    /**
     * Changes the plan now and charges the difference for the rest of the period. Going from monthly to yearly starts a
     * new year today instead, less what is left of the month.
     */
    public function changeNow(WorkspaceSubscription $subscription, Plan $plan, int $prorationDate, BillingInterval $interval = BillingInterval::Month): StripeSubscriptionState;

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

    /** What invoices are charged to and made out to. Null before the workspace has been to checkout. */
    public function billingDetails(Workspace $workspace): ?BillingDetails;

    /**
     * Changes the name, email, address and tax number on invoices from now on.
     *
     * @throws WorkspaceBillingException when the tax number is not one the country uses
     */
    public function updateBillingDetails(Workspace $workspace, BillingDetails $details): void;

    /** The key that puts the provider's card form on our page, or null when a card can only be changed on its own page. */
    public function cardFormKey(): ?string;

    /** Lets the browser hand one card straight to the provider, so its number never reaches Lifna. */
    public function startCardChange(Workspace $workspace): string;

    /** Charges the plan and the servers to the card the browser saved. Returns false when it isn't this workspace's, or wasn't saved. */
    public function finishCardChange(Workspace $workspace, string $setupId): bool;

    /** The provider's own page for card and billing details, for when the form on ours can't be used. */
    public function portalUrl(Workspace $workspace, string $returnUrl): string;
}
