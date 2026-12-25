<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\BillingPlanCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * Customers, subscriptions and prices saved while Lifna ran on test keys mean nothing to a live Stripe account, and
 * asking for one fails. Only what Stripe itself says it has never heard of is touched.
 */
class ForgetUnknownStripeRecordsCommand extends Command
{
    protected $signature = 'lifna:stripe:forget-unknown {--apply : Clear them, instead of only listing them}';

    protected $description = 'Find saved Stripe customers and prices the current keys don\'t know, such as ones from test mode';

    public function handle(BillingPlanCatalog $catalogue, PlanCatalogue $plans, WorkspaceSubscriptions $subscriptions): int
    {
        $apply = (bool) $this->option('apply');
        $secret = config('cashier.secret');
        $live = is_string($secret) && preg_match('/^(sk|rk)_live_/', $secret) === 1;
        $this->info($live ? 'Using live Stripe keys.' : 'Using test Stripe keys.');
        if ($apply && ! $live) {
            $this->error('Nothing was cleared. With test keys, real customers are the ones that look unknown. Put the live keys in first.');

            return self::FAILURE;
        }

        $found = 0;
        User::withTrashed()->whereNotNull('stripe_id')->eachById(function (User $user) use ($apply, &$found): void {
            if ($this->knows(fn (StripeClient $stripe) => $stripe->customers->retrieve((string) $user->stripe_id))) {
                return;
            }
            $found++;
            $paying = Site::where('user_id', $user->id)->where('billing_status', 'active')->count();
            $this->line("User {$user->id}: customer {$user->stripe_id}, {$user->subscriptions()->count()} saved subscriptions, {$paying} sites marked as paying");
            if ($apply) {
                DB::transaction(function () use ($user): void {
                    $user->subscriptions()->update(['stripe_status' => 'canceled', 'ends_at' => now()]);
                    $user->forceFill(['stripe_id' => null, 'pm_type' => null, 'pm_last_four' => null, 'live_plan_coupon_id' => null])->save();
                });
            }
        });

        Workspace::query()->whereNotNull('stripe_id')->eachById(function (Workspace $workspace) use ($apply, $subscriptions, &$found): void {
            if ($this->knows(fn (StripeClient $stripe) => $stripe->customers->retrieve((string) $workspace->stripe_id))) {
                return;
            }
            $found++;
            $this->line("Workspace {$workspace->id}: customer {$workspace->stripe_id}, {$workspace->subscriptions()->count()} saved plans");
            if ($apply) {
                DB::transaction(function () use ($workspace, $subscriptions): void {
                    // Removed rather than ended, so a plan nobody paid for doesn't use up the trial or the launch price.
                    $workspace->subscriptions()->delete();
                    DB::table('workspace_trials')->where('workspace_id', $workspace->id)->delete();
                    $subscriptions->record($workspace, 'stripe_reset', 'Plan and card from Stripe test mode were cleared');
                    $workspace->update(['stripe_id' => null, 'pm_type' => null, 'pm_last_four' => null]);
                });
            }
        });

        $prices = 0;
        foreach ($catalogue->items() as $item) {
            $id = $item['stripe_price_id'];
            if ($id !== null && ! $this->knows(fn (StripeClient $stripe) => $stripe->prices->retrieve($id))) {
                $prices++;
                $this->warn("{$item['env']}={$id} is not a price in this Stripe account. Empty it, then run lifna:billing-plans --create.");
            }
        }
        foreach ($plans->all() as $plan) {
            $id = $plan->stripeProductId;
            if ($id !== null && ! $this->knows(fn (StripeClient $stripe) => $stripe->products->retrieve($id))) {
                $prices++;
                $this->warn('LIFNA_PLAN_' . strtoupper($plan->key) . "_STRIPE_PRODUCT_ID={$id} is not a product in this Stripe account. Empty it.");
            }
        }

        $this->info(match (true) {
            $found === 0 && $prices === 0 => 'Everything saved is known to Stripe.',
            $found === 0 => 'Every saved customer is known to Stripe.',
            $apply => "Cleared {$found}. They get a new Stripe customer the next time they pay.",
            default => "{$found} to clear. Nothing has changed. Run again with --apply to clear them.",
        });

        return self::SUCCESS;
    }

    /** @param  callable(StripeClient): mixed  $ask */
    private function knows(callable $ask): bool
    {
        try {
            $ask(app()->bound(StripeClient::class) ? app(StripeClient::class) : Cashier::stripe());

            return true;
        } catch (InvalidRequestException $e) {
            if ($e->getStripeCode() === 'resource_missing') {
                return false;
            }
            throw $e;
        }
    }
}
