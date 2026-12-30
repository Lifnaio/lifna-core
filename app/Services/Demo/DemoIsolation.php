<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Team;
use App\Models\User;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\CurrentTeam;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Settings a demo install always runs with, whatever its environment variables say, so a preview can
 * never send real email, charge a card, reach a server or call a paid API, and can sleep when idle.
 */
class DemoIsolation
{
    public static function apply(): void
    {
        config([
            // Jobs wait in the database and run after the response that queued them (see below), so the
            // page shows the operation in progress and no worker has to stay awake polling a queue.
            'queue.default' => 'database',
            'queue.connections.database.connection' => null,
            // Email is written to the application log, never sent.
            'mail.default' => 'log',
            // Backups stay on the app's own disk; nothing is copied off site.
            'lifna.backup_offsite.disk' => null,
            // Servers and dedicated hosting are shown and simulated; there is no Docker daemon to call.
            'lifna.pod.enabled' => true,
            'lifna.pod.auto_upgrade' => false,
            'lifna.docker.enabled' => false,
            // Without tokens no provider can be picked, so no order can ever reach Hetzner, DigitalOcean or OVHcloud.
            'lifna.hetzner.api_token' => null,
            'lifna.digitalocean.api_token' => null,
            'lifna.ovhcloud.client_secret' => null,
            // Errors and performance are stored in Lifna's own database, and the example data includes both, so
            // Monitoring shows populated pages. Nothing is sent anywhere.
            'lifna.error_tracking.enabled' => true,
            'lifna.performance.enabled' => true,
            // No live Git: GitHub sign-in and repository import are hidden; starter sites are used instead.
            'lifna.github.client_id' => null,
            'lifna.github.client_secret' => null,
            // Paid AI features stay off rather than calling a provider.
            'lifna.ai.openai_api_key' => null,
        ]);

        // Payments are simulated: whatever keys are set, live or test, plans are tracked in Lifna only and nothing reaches Stripe.
        config(['cashier.secret' => null, 'cashier.key' => null, 'lifna.live_plan_stripe_price_id' => null]);
        // Workspace plans are on so they can be tried, at the catalogue's prices, against a simulated payment page.
        config(['lifna.plans.moves_enabled' => true, 'lifna.plans.billing_enabled' => true, 'lifna.plans.prices_confirmed' => true, 'lifna.plans.tax_mode' => config('lifna.plans.tax_mode') ?: 'vat_rate']);
        foreach (array_keys((array) config('lifna.plans.tiers')) as $tier) {
            config(["lifna.plans.tiers.{$tier}.stripe_price_id" => "price_demo_{$tier}", "lifna.plans.tiers.{$tier}.stripe_yearly_price_id" => "price_demo_{$tier}_yearly", "lifna.plans.tiers.{$tier}.previous_stripe_price_ids" => '']);
        }
        app()->bind(SubscriptionGateway::class, SimulatedSubscriptionGateway::class);

        // Test accounts start in their team, where the example sites live, as the mockups show.
        Event::listen(Login::class, function (Login $event): void {
            $user = $event->user;
            $team = $user instanceof User ? $user->teams()->orderBy('teams.id')->first() : null;
            if ($user instanceof User && $team instanceof Team) {
                app(CurrentTeam::class)->switch($user, $team);
            }
        });

        // Simulated background work: once the response has gone to the browser, drain what this request
        // queued. The page polls and sees the operation run and finish, as it would with a real worker.
        if (! app()->runningInConsole()) {
            app()->terminating(static function (): void {
                if (! DB::table('jobs')->exists()) {
                    return;
                }
                Artisan::call('queue:work', [
                    'connection' => 'database',
                    '--queue' => config()->string('lifna.worker_queues'),
                    '--stop-when-empty' => true,
                    '--tries' => 1,
                    '--sleep' => 0,
                    '--max-time' => 60,
                ]);
            });
        }

        // Anything that still tries to reach the outside world fails fast instead of contacting a real service.
        Http::preventStrayRequests();
    }
}
