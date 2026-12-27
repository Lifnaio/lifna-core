<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Enums\WorkspaceBillingState;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\ServerMonthlyPrice;
use App\Services\BillingDealResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/** Everything a workspace's billing pages show about its plan, its servers and who charges for each. */
class WorkspaceOverview
{
    public function __construct(
        private readonly WorkspaceBilling $billing,
        private readonly PlanCatalogue $plans,
        private readonly ServerMonthlyPrice $prices,
        private readonly BillingDealResolver $deals,
    ) {}

    /**
     * @return array{workspace: Workspace, state: WorkspaceBillingState, subscription: WorkspaceSubscription|null, plan: Plan|null, nextPlan: Plan|null, used: int, limit: int|null, sites: int, environments: int, pausesAt: Carbon|null, servers: list<array{server: Server, through_lifna: bool, invoiced: bool, pence: int|null, sites: int, environments: int, updates: int}>, lifnaServersPence: int, lifnaServers: int, subscriptionPence: int, listPence: int, launchOffPence: int, launchEndsAt: Carbon|null, deal: BillingDeal|null}
     */
    public function for(Workspace $workspace): array
    {
        $subscription = $workspace->subscription();
        $servers = $this->servers($workspace);
        $billed = array_filter($servers, fn (array $row): bool => $row['invoiced']);
        $sites = $this->sites($workspace);
        $deal = $this->deals->forWorkspace($workspace);
        $listPence = $subscription instanceof WorkspaceSubscription && $subscription->isPaid() && ! $subscription->hasEnded() && $subscription->cancels_at === null
            ? ($this->plans->find($subscription->next_plan_key)->pricePence ?? $subscription->price_pence)
            : 0;

        $launchEndsAt = $subscription?->onLaunchPrice() === true ? $subscription->launch_ends_at : null;
        // A booked move down can start after the launch price has ended.
        $shown = $subscription?->next_plan_at !== null && $launchEndsAt?->lte($subscription->next_plan_at) ? null : $this->plans->find($subscription->next_plan_key ?? $subscription?->plan_key);
        $launchOff = $launchEndsAt !== null && $listPence > 0 ? $shown?->launchOffPence() ?? 0 : 0;

        return [
            'workspace' => $workspace,
            'state' => $this->billing->state($workspace),
            'subscription' => $subscription,
            'plan' => $this->plans->find($subscription?->plan_key),
            'nextPlan' => $this->plans->find($subscription?->next_plan_key),
            'used' => $this->billing->serversUsed($workspace),
            'limit' => $this->billing->serverLimit($workspace),
            'sites' => (clone $sites)->count(),
            'environments' => Environment::query()->whereIn('site_id', $sites->select('id'))->where('type', '!=', 'update')->count(),
            'pausesAt' => $subscription instanceof WorkspaceSubscription ? $this->billing->pausesAt($subscription) : null,
            'servers' => $servers,
            'lifnaServersPence' => array_sum(array_column($billed, 'pence')),
            'lifnaServers' => count($billed),
            'subscriptionPence' => max(0, $listPence - ($deal?->discountPence($listPence) ?? 0) - $launchOff),
            'launchOffPence' => $launchOff,
            'launchEndsAt' => $launchEndsAt,
            'listPence' => $listPence,
            'deal' => $deal,
        ];
    }

    /**
     * What every workspace with a plan pays for it each month, before servers. A trial with a card counts, because it is
     * charged when it ends unless the customer cancels.
     *
     * @return array{pence: int, plans: int, trials: int}
     */
    public function monthlyPlans(): array
    {
        $total = ['pence' => 0, 'plans' => 0, 'trials' => 0];
        foreach (Workspace::query()->with(['user', 'team'])->whereHas('subscriptions')->lazyById() as $workspace) {
            $row = $this->for($workspace);
            if (! in_array($row['state'], [WorkspaceBillingState::Trial, WorkspaceBillingState::Active, WorkspaceBillingState::Grace], true)) {
                continue;
            }
            if ($row['subscription']?->hasEnded() !== false) {
                continue;
            }
            $total['pence'] += $row['subscriptionPence'];
            $total[$row['state'] === WorkspaceBillingState::Trial ? 'trials' : 'plans']++;
        }

        return $total;
    }

    /** @return list<array{server: Server, through_lifna: bool, invoiced: bool, pence: int|null, sites: int, environments: int, updates: int}> */
    public function servers(Workspace $workspace): array
    {
        /** @var Collection<int, Server> $servers */
        $servers = $workspace->servers()->with(['workspace', 'user'])->where('status', '!=', 'revoked')->whereNull('revoked_at')->orderBy('name')->get();
        $counts = Environment::query()->whereIn('server_id', $servers->modelKeys())
            ->selectRaw("server_id, count(distinct case when type != 'update' then site_id end) as sites, sum(case when type != 'update' then 1 else 0 end) as environments, sum(case when type = 'update' then 1 else 0 end) as updates")->groupBy('server_id')->get()->keyBy('server_id');

        return array_values($servers->map(function (Server $server) use ($counts): array {
            $count = $counts->get($server->id);
            $pence = $this->prices->pence($server);

            return [
                'server' => $server,
                'through_lifna' => $pence !== null || $server->costIsPassedThrough(),
                // Nothing goes on an invoice until a price is recorded, as with a server that was handed over.
                'invoiced' => $pence !== null,
                'pence' => $pence,
                'sites' => is_numeric($count?->getAttribute('sites')) ? (int) $count->getAttribute('sites') : 0,
                'environments' => is_numeric($count?->getAttribute('environments')) ? (int) $count->getAttribute('environments') : 0,
                // Kept apart: no site lives here because of them, but without them a server in use looks empty.
                'updates' => is_numeric($count?->getAttribute('updates')) ? (int) $count->getAttribute('updates') : 0,
            ];
        })->all());
    }

    /** @return Builder<Site> */
    private function sites(Workspace $workspace): Builder
    {
        return $workspace->team_id !== null
            ? Site::query()->where('team_id', $workspace->team_id)
            : Site::query()->where('user_id', $workspace->user_id)->whereNull('team_id');
    }
}
