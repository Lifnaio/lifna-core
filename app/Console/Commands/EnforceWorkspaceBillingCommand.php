<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\WorkspaceBillingNotification;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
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

    private function remind(Workspace $workspace, WorkspaceSubscription $subscription, WorkspaceBilling $billing, WorkspaceSubscriptions $subscriptions): void
    {
        $send = function (string $name, string $summary, WorkspaceBillingNotification $notification) use ($workspace, $subscription, $subscriptions): void {
            if ($subscriptions->record($workspace, 'reminder', $summary, null, "reminder:{$subscription->id}:{$name}")) {
                Notification::send($workspace->billingContacts(), $notification);
            }
        };

        if ($subscription->onTrial() && $subscription->trial_ends_at !== null && $subscription->trial_ends_at->lte(now()->addDays(3))) {
            $send('trial', 'Reminded about the end of the trial', WorkspaceBillingNotification::trialEnding($workspace, $subscription->trial_ends_at, $subscription->isPaid()));

            return;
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
