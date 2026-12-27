<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Enums\WorkspaceBillingState as State;
use App\Exceptions\WorkspaceBillingException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\PlanCatalogue;
use Illuminate\Support\Carbon;

/**
 * What a workspace may do on its plan. Running sites, backups, security checks, certificates and deployments a person
 * starts are never refused here: only new servers, sites and environments, and deployments that start on their own.
 */
class WorkspaceBilling
{
    /** Sites nobody pays for one by one. A free site has no per-site plan to leave, so it must not keep its owner from choosing one. */
    public const array NOT_PER_SITE = ['server', 'cancelled', 'exempt'];

    public function __construct(private readonly PlanCatalogue $plans) {}

    public function state(Workspace $workspace): State
    {
        if (! $this->plans->billingEnabled()) {
            return State::NotApplied;
        }
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription) {
            return $this->onOlderPlan($workspace) ? State::NotApplied : State::NoPlan;
        }

        $pausesAt = $this->pausesAt($subscription);

        return match (true) {
            $pausesAt instanceof Carbon => $pausesAt->isFuture() ? State::Grace : State::Paused,
            $subscription->onTrial() => State::Trial,
            default => State::Active,
        };
    }

    /** When changes pause, for a plan that is unpaid or over; null while all is well. */
    public function pausesAt(WorkspaceSubscription $subscription): ?Carbon
    {
        $since = $subscription->endedOn() ?? $subscription->past_due_since;

        return $since?->copy()->addDays($this->plans->graceDays());
    }

    /** How many servers the workspace may have, or null when nothing limits it. */
    public function serverLimit(Workspace $workspace): ?int
    {
        $state = $this->state($workspace);
        if ($state === State::NotApplied) {
            return null;
        }
        if ($state === State::Paused) {
            return 0;
        }
        if ($workspace->approved_servers !== null) {
            return $workspace->approved_servers;
        }
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription) {
            return 0;
        }

        // Once a smaller plan is booked, servers beyond it would only have to be removed again.
        $next = $this->plans->find($subscription->next_plan_key);

        return $next instanceof \App\Services\Billing\Plan ? min($subscription->servers, $next->servers) : $subscription->servers;
    }

    /** Every server that isn't removed holds a place, including one still being created or switched off. */
    public function serversUsed(Workspace $workspace): int
    {
        return $workspace->servers()->where('status', '!=', 'revoked')->whereNull('revoked_at')->count();
    }

    /**
     * Takes a place for one more server. Server::save() calls it inside a transaction: the workspace row stays locked
     * until that commits, so two requests can't both take the last place.
     */
    public function claimServer(int $workspaceId): void
    {
        if (! $this->plans->billingEnabled()) {
            return;
        }
        $workspace = Workspace::whereKey($workspaceId)->lockForUpdate()->firstOrFail();
        $limit = $this->serverLimit($workspace);
        if ($limit === null) {
            return;
        }
        // A locking read sees what other requests have committed, even when this transaction began before they did.
        $used = $workspace->servers()->where('status', '!=', 'revoked')->whereNull('revoked_at')->lockForUpdate()->count();
        if ($used < $limit) {
            return;
        }

        throw new WorkspaceBillingException($this->serverRefusal($workspace, $limit), 'servers');
    }

    /** Why another server would be refused right now, or null when there is room. */
    public function newServerRefusal(Workspace $workspace): ?string
    {
        $limit = $this->serverLimit($workspace);

        return $limit === null || $this->serversUsed($workspace) < $limit ? null : $this->serverRefusal($workspace, $limit);
    }

    /** Why a new site or environment would be refused right now, or null when it is allowed. */
    public function changeRefusal(Workspace $workspace): ?string
    {
        if ($this->state($workspace) !== State::Paused) {
            return null;
        }

        return "New sites and environments are paused for {$workspace->name()} until its plan is paid. Sites you already have keep running, and you can still deploy them.";
    }

    public function assertCanAdd(Workspace $workspace): void
    {
        $refusal = $this->changeRefusal($workspace);
        if ($refusal !== null) {
            throw new WorkspaceBillingException($refusal, 'paused');
        }
    }

    /** Sites on the older per-site plan have their own payment rules, so this never applies to them. */
    public function pausesAutomaticDeploys(Site $site): bool
    {
        if (! $this->plans->billingEnabled() || $site->billing_status !== 'server') {
            return false;
        }
        $workspace = Workspace::forSite($site);

        return $workspace instanceof Workspace && $this->state($workspace) === State::Paused;
    }

    /** Someone still paying per site isn't limited or asked to choose a plan until they move. */
    public function onOlderPlan(Workspace $workspace): bool
    {
        $sites = $workspace->team_id !== null
            ? Site::query()->where('team_id', $workspace->team_id)
            : Site::query()->where('user_id', $workspace->user_id)->whereNull('team_id');
        // Its servers may also run a team's older sites, as they could before a server belonged to a team.
        if ($sites->whereNotIn('billing_status', self::NOT_PER_SITE)->exists()) {
            return true;
        }

        return (bool) Environment::query()->whereIn('server_id', $workspace->servers()->select('id'))
            ->whereHas('site', fn ($site) => $site->whereNotIn('billing_status', self::NOT_PER_SITE))->exists();
    }

    private function serverRefusal(Workspace $workspace, int $limit): string
    {
        $state = $this->state($workspace);
        if ($state === State::Paused) {
            return "New servers are paused for {$workspace->name()} until its plan is paid. Servers you already have keep running.";
        }
        if ($limit === 0) {
            return 'Choose a plan before adding a server.';
        }
        $plan = $this->plans->find($workspace->subscription()?->plan_key);
        $covers = ($plan->label ?? 'Your plan') . ' covers ' . ($limit === 1 ? 'one server' : "{$limit} servers");

        return "{$covers}, and {$workspace->name()} has {$this->serversUsed($workspace)}. Move up a plan or remove a server first. You can still add sites to the servers you have.";
    }

    public static function holdsPlace(Server $server): bool
    {
        return $server->workspace_id !== null && ! $server->isRevoked();
    }
}
