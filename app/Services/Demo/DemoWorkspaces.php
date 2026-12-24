<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\PlanCatalogue;
use App\Services\TeamService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One workspace in each billing state, all owned by one account, so a tester changes scenario with the workspace
 * switcher. Every name is made up, and every payment is simulated.
 */
class DemoWorkspaces
{
    public function __construct(private readonly TeamService $teams, private readonly PlanCatalogue $plans) {}

    public function seed(User $owner): void
    {
        $now = Carbon::now()->startOfMinute();

        $this->workspace($owner, null, 'starter', $now->copy()->subMonthsNoOverflow(2)->subDays(4), [['own', 1]], ['note' => 'Started Starter']);
        $this->workspace($owner, 'Harbour Lane Studio', 'professional', $now->copy()->subMonthsNoOverflow(4)->subDays(11), [['hetzner', 6], ['own', 4, 1800], ['own', 1]], [
            'events' => [['Started a 14-day Starter trial', 145], ['Started Starter', 134], ['Moved up from Starter to Professional', 60]],
        ]);
        $this->workspace($owner, 'Larkspur Digital', 'agency', $now->copy()->subMonthsNoOverflow(6)->subDays(2), [['hetzner', 5], ['hetzner', 4], ['digitalocean', 3], ['own', 6, 4200], ['own', 2, 2400], ['own', 2], ['hetzner', 1]], ['note' => 'Started Agency']);
        $this->workspace($owner, 'Tidewell Pottery', 'starter', $now->copy()->subDays(23), [['own', 2, 900]], ['note' => 'Started Starter']);
        $this->workspace($owner, 'Quayside Collective', 'starter', $now->copy()->subDays(5), [['own', 1]], ['trial_ends_at' => $now->copy()->addDays(9), 'note' => 'Started a 14-day Starter trial']);
        $this->workspace($owner, 'Moss and Fern', 'starter', $now->copy()->subDays(17), [['own', 1]], ['trial_ends_at' => $now->copy()->subDays(3), 'note' => 'Started a 14-day Starter trial']);
        $this->workspace($owner, 'Copperline Cycles', 'professional', $now->copy()->subMonthsNoOverflow(2)->subDays(3), [['hetzner', 3], ['own', 2, 1400]], ['past_due_since' => $now->copy()->subDays(3), 'note' => 'Started Professional', 'failed' => 3]);
        $this->workspace($owner, 'Ridgeway Theatre', 'starter', $now->copy()->subMonthsNoOverflow(3)->subDays(20), [['own', 2]], ['past_due_since' => $now->copy()->subDays(20), 'note' => 'Started Starter', 'failed' => 20]);
        $this->workspace($owner, 'Oakhurst Primary', 'starter', $now->copy()->subMonthsNoOverflow(3)->subDays(8), [['own', 1, 1100]], ['events' => [['Started Starter', 100], ['A payment failed', 8], ['The unpaid invoice was paid', 6]]]);
        $this->workspace($owner, 'Bellwether Books', 'professional', $now->copy()->subMonthsNoOverflow(5)->subDays(12), [['hetzner', 2], ['own', 1, 1600]], ['cancelled' => true, 'events' => [['Started Professional', 162], ['Cancelled the plan', 1]]]);
        $this->workspace($owner, 'Silverbirch Lodges', 'starter', $now->copy()->subMonthsNoOverflow(4)->subDays(26), [['own', 1]], ['ended_at' => $now->copy()->subDays(26), 'events' => [['Started Starter', 146], ['Cancelled the plan', 40], ['The plan ended', 26]]]);
    }

    /**
     * @param  list<array{0: string, 1: int, 2?: int}>  $servers  who supplies it, how many sites, and what the customer pays for their own
     * @param  array{trial_ends_at?: Carbon, past_due_since?: Carbon, ended_at?: Carbon, cancelled?: bool, note?: string, failed?: int, events?: list<array{0: string, 1: int}>}  $with
     */
    private function workspace(User $owner, ?string $team, string $plan, Carbon $started, array $servers, array $with): void
    {
        $made = $team === null ? null : $this->teams->create($owner, $team);
        $workspace = $made instanceof Team ? Workspace::forTeam($made) : Workspace::forUser($owner);
        $sold = $this->plans->find($plan) ?? throw new \RuntimeException("No plan called {$plan}.");
        $onTrial = isset($with['trial_ends_at']);

        $renews = $started->copy();
        while ($renews->isPast()) {
            $renews->addMonthNoOverflow();
        }
        $subscription = new WorkspaceSubscription;
        $subscription->forceFill([
            'workspace_id' => $workspace->id, 'plan_key' => $sold->key, 'price_pence' => $sold->pricePence, 'currency' => $sold->currency, 'servers' => $sold->servers,
            'status' => $onTrial ? 'trialing' : 'active', 'stripe_subscription_id' => $onTrial ? null : "sub_demo_{$workspace->id}_1",
            'stripe_price_id' => $onTrial ? null : $sold->stripePriceId, 'trial_ends_at' => $onTrial ? $renews : null,
            'current_period_ends_at' => $onTrial ? null : $renews, 'created_at' => $started,
        ])->save();
        if (! $onTrial) {
            $workspace->update(['stripe_id' => "cus_demo_{$workspace->id}", 'pm_type' => 'visa', 'pm_last_four' => '4242']);
        }

        // Servers are added while the plan is in order, as they would have been, and its present state is set last.
        $prefix = Str::before(Str::slug($team ?? $owner->name), '-');
        foreach ($servers as $index => $server) {
            $this->server($owner, $workspace, $made, "{$prefix}-" . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT), $server, $index);
        }
        $subscription->update(array_filter([
            'trial_ends_at' => $with['trial_ends_at'] ?? null,
            'past_due_since' => $with['past_due_since'] ?? null,
            'status' => isset($with['past_due_since']) ? 'past_due' : (isset($with['ended_at']) ? 'canceled' : null),
            'ended_at' => $with['ended_at'] ?? null,
            'cancels_at' => ($with['cancelled'] ?? false) ? $renews : null,
        ]));

        $events = $with['events'] ?? [[$with['note'] ?? 'Started ' . $sold->label, (int) $started->diffInDays(now())]];
        if (isset($with['failed'])) {
            $events[] = ['A payment failed', $with['failed']];
        }
        foreach ($events as [$summary, $daysAgo]) {
            DB::table('workspace_billing_events')->insert([
                'workspace_id' => $workspace->id, 'type' => 'demo', 'summary' => $summary, 'created_at' => now()->subDays($daysAgo),
                'user_id' => in_array($summary, ['A payment failed', 'The plan ended'], true) ? null : $owner->id,
            ]);
        }
    }

    /** @param  array{0: string, 1: int, 2?: int}  $spec */
    private function server(User $owner, Workspace $workspace, ?Team $team, string $name, array $spec, int $index): void
    {
        [$provider, $sites] = $spec;
        $own = $provider === 'own';
        $gigabytes = [8, 16, 4][$index % 3];
        $server = new Server;
        $server->forceFill([
            'name' => $name, 'slug' => $name, 'pool' => 'shared', 'provider' => $own ? 'manual' : $provider, 'status' => 'active',
            'user_id' => $owner->id, 'workspace_id' => $workspace->id, 'own_cost_pence' => $spec[2] ?? null,
            'provider_server_type' => $own ? null : ($provider === 'hetzner' ? 'cx33' : 's-2vcpu-4gb'), 'provider_location' => $own ? null : ($provider === 'hetzner' ? 'fsn1' : 'lon1'),
            'monthly_price_pence' => $own ? null : ($provider === 'hetzner' ? 779 : 1980),
            'public_ipv4' => '203.0.113.' . (50 + $workspace->id * 8 % 190 + $index), 'last_heartbeat_at' => now(), 'pod_version' => 'demo', 'capabilities' => DemoSeeder::CAPABILITIES,
            'capacity' => [
                'cpu_cores' => 4, 'memory_bytes' => $gigabytes * 1024 ** 3, 'memory_used_bytes' => (int) ($gigabytes * 1024 ** 3 * min(0.9, 0.18 + $sites * 0.09)),
                'disk_bytes' => 80 * 1024 ** 3, 'disk_used_bytes' => (6 + $sites * 7) * 1024 ** 3,
            ],
        ])->save();

        for ($number = 1; $number <= $sites; $number++) {
            $this->site($owner, $team, $server, $name, $number);
        }
    }

    private function site(User $owner, ?Team $team, Server $server, string $prefix, int $number): void
    {
        $label = ['Main site', 'Shop', 'Events', 'Careers', 'Archive', 'Journal'][($number - 1) % 6];
        $slug = "{$prefix}-" . Str::slug($label);
        $site = new Site;
        $site->forceFill([
            'user_id' => $owner->id, 'team_id' => $team?->id, 'name' => ($team->name ?? 'Nadia Frost') . ' ' . Str::lower($label), 'slug' => $slug,
            'hosting' => 'dedicated', 'server_id' => $server->id, 'billing_status' => 'server', 'type' => 'new', 'drupal_package' => 'drupal/cms', 'status' => 'active',
            'git_default_branch' => 'main', 'git_develop_branch' => 'develop', 'php_version' => config()->string('lifna.default_php_version'), 'drupal_version' => '11.2.4',
            'created_at' => now()->subDays(80),
        ])->save();
        foreach ($number === 1 ? ['main' => 'production', 'develop' => 'development'] : ['main' => 'production'] as $name => $type) {
            $environment = new Environment;
            $environment->forceFill([
                'site_id' => $site->id, 'server_id' => $server->id, 'name' => $name, 'slug' => $name, 'type' => $type, 'branch' => $name, 'status' => 'active',
                'is_primary' => $type === 'production', 'url' => 'https://' . ($type === 'production' ? '' : 'develop.') . $slug . '.' . $site->siteDomain(),
                'health_ok' => true, 'last_health_check_at' => now()->subMinutes(2), 'php_version' => $site->php_version, 'deploy_mode' => $type === 'production' ? 'manual' : 'auto',
                'drupal_installed_at' => now()->subDays(78), 'last_deploy_at' => now()->subDays($number), 'created_at' => $site->created_at,
            ])->save();
        }
    }
}
