<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingInterval;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\WorkspaceBillingNotification;
use App\Services\Billing\Money;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\BillingDealResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Catches up with Stripe in case an event was missed, and sends each trial and payment reminder once. Pausing itself
 * needs no job: WorkspaceBilling works it out from the dates. This never deletes or stops anything.
 */
class EnforceWorkspaceBillingCommand extends Command
{
    protected $signature = 'lifna:workspace-billing';

    protected $description = 'Check workspace subscriptions against Stripe and send trial and payment reminders';

    public function handle(PlanCatalogue $plans, SubscriptionGateway $gateway, WorkspaceSubscriptions $subscriptions, WorkspaceBilling $billing): int
    {
        if (! $plans->billingEnabled()) {
            $this->info('Workspace billing is off.');

            return self::SUCCESS;
        }

        $failed = 0;
        WorkspaceSubscription::query()->whereNotNull('stripe_subscription_id')->whereNull('ended_at')->eachById(function (WorkspaceSubscription $subscription) use ($gateway, $subscriptions, &$failed): void {
            try {
                $subscriptions->sync($gateway->retrieve((string) $subscription->stripe_subscription_id));
            } catch (\Throwable $e) {
                $failed++;
                report($e);
            }
        });

        Workspace::query()->whereHas('subscriptions')->eachById(function (Workspace $workspace) use ($billing, $subscriptions): void {
            $subscription = $workspace->subscription();
            if ($subscription instanceof WorkspaceSubscription) {
                $this->remind($workspace, $subscription, $billing, $subscriptions);
            }
        });

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function launchPrice(WorkspaceSubscription $subscription): ?string
    {
        $plan = app(PlanCatalogue::class)->find($subscription->plan_key);

        return $subscription->onLaunchPrice() && $plan?->launchPence !== null
            ? Money::short($subscription->price_pence - $plan->launchOffPence()) . ', the launch price. It is ' . Money::short($subscription->price_pence) . " a month from {$subscription->launch_ends_at?->format('j F Y')}"
            : null;
    }

    private function yearlyPrice(Workspace $workspace, WorkspaceSubscription $subscription): ?string
    {
        $deal = app(BillingDealResolver::class)->forWorkspace($workspace);

        return $subscription->billing_interval === BillingInterval::Year
            ? Money::short($subscription->price_pence - ($deal?->discountPence($subscription->price_pence, BillingInterval::Year) ?? 0))
            : null;
    }

    private function remind(Workspace $workspace, WorkspaceSubscription $subscription, WorkspaceBilling $billing, WorkspaceSubscriptions $subscriptions): void
    {
        $send = function (string $name, string $summary, WorkspaceBillingNotification $notification) use ($workspace, $subscription, $subscriptions): void {
            if ($subscriptions->record($workspace, 'reminder', $summary, null, "reminder:{$subscription->id}:{$name}")) {
                Notification::send($workspace->billingContacts(), $notification);
            }
        };

        if ($subscription->onTrial() && $subscription->trial_ends_at !== null && $subscription->trial_ends_at->lte(now()->addDays(3))) {
            $send('trial', 'Reminded about the end of the trial', WorkspaceBillingNotification::trialEnding($workspace, $subscription->trial_ends_at, $subscription->isPaid(), $this->launchPrice($subscription) ?? $this->yearlyPrice($workspace, $subscription), $subscription->billing_interval));

            return;
        }

        $plan = app(PlanCatalogue::class)->find($subscription->plan_key);
        if ($subscription->onLaunchPrice() && $subscription->cancels_at === null && $plan?->launchPence !== null && $subscription->launch_ends_at?->lte(now()->addDays(7))) {
            $send('launch', 'Told that the launch price is about to end', WorkspaceBillingNotification::launchEnding(
                $workspace, $subscription->launch_ends_at, $plan->label, Money::short($subscription->price_pence - $plan->launchOffPence()), Money::short($subscription->price_pence),
            ));
        }

        // A year is long enough to forget about, so nobody is charged for the next one without notice.
        $renews = $subscription->current_period_ends_at;
        $yearly = $this->yearlyPrice($workspace, $subscription);
        if ($yearly !== null && $yearly !== Money::short(0) && $subscription->isPaid() && ! $subscription->onTrial() && ! $subscription->hasEnded() && $subscription->past_due_since === null
            && $subscription->cancels_at === null && $subscription->next_plan_key === null && $renews?->isFuture() === true && $renews->lte(now()->addDays(30))) {
            $send("renewal:{$renews->toDateString()}", "Reminded that the plan renews on {$renews->format('j M Y')}", WorkspaceBillingNotification::yearlyRenewal($workspace, $renews, $plan->label ?? 'Your plan', $yearly));
        }

        $pausesAt = $billing->pausesAt($subscription);
        if (! $pausesAt instanceof \Illuminate\Support\Carbon) {
            return;
        }
        $since = $subscription->endedOn() ?? $subscription->past_due_since ?? now();
        // The date is in the name so a second failed payment months later gets its own reminders.
        if ($pausesAt->isPast()) {
            $send("paused:{$since->toDateString()}", 'Told that changes are paused', WorkspaceBillingNotification::paused($workspace));

            return;
        }
        $day = (int) floor($since->diffInDays(now(), true));
        $due = array_values(array_filter([3, 7, 12], fn (int $step): bool => $day >= $step));
        if ($due !== []) {
            $step = max($due);
            $send("pausing:{$since->toDateString()}:{$step}", "Reminded that changes pause on {$pausesAt->format('j M Y')}", WorkspaceBillingNotification::pausing($workspace, $pausesAt));
        }
    }
}
