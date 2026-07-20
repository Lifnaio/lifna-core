<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;

/**
 * Advance sites through the failed-payment grace ladder:
 *   day 0: status set to past_due (notification sent by webhook handler)
 *   day 7: restrict deploys (cannot deploy or change domain)
 *   day 14: suspend live site (Traefik label removed → returns 503)
 *
 * Reverse direction is handled by the Stripe `invoice.payment_succeeded` webhook,
 * which flips billing_status back to active.
 */
class EnforceBillingStatesCommand extends Command
{
    protected $signature = 'lifna:enforce-billing-states';

    protected $description = 'Advance sites through the failed-payment grace ladder';

    public function handle(): int
    {
        $now = now();

        // past_due → restricted after 7 days
        Site::where('billing_status', 'past_due')
            ->where('payment_failed_at', '<', $now->copy()->subDays(7))
            ->each(function (Site $site): void {
                $site->update(['billing_status' => 'restricted']);
                $this->line("  restricted: {$site->slug}");
            });

        // restricted → suspended after 14 days total
        Site::where('billing_status', 'restricted')
            ->where('payment_failed_at', '<', $now->copy()->subDays(14))
            ->each(function (Site $site): void {
                $site->update(['billing_status' => 'suspended']);
                $this->line("  suspended: {$site->slug}");
            });

        $this->info('Billing-state enforcement complete.');

        return self::SUCCESS;
    }
}
