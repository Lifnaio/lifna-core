<?php

declare(strict_types=1);

namespace App\Services\Billing\Workspaces;

use App\Exceptions\WorkspaceBillingException;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\ServerMonthlyPrice;
use App\Services\BillingDealResolver;
use App\Services\LivePlanSubscriptionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moving a customer from the older per-site plan to a workspace plan, one customer at a time and only once they agree.
 * Looking changes nothing. Opening a move makes the new plan available to them; the old one ends when they start it.
 */
class OlderPlanMove
{
    public function __construct(
        private readonly PlanCatalogue $plans,
        private readonly ServerMonthlyPrice $prices,
        private readonly BillingDealResolver $deals,
        private readonly LivePlanSubscriptionService $livePlan,
    ) {}

    public static function switchedOn(): bool
    {
        return config()->boolean('lifna.plans.moves_enabled', false);
    }

    /** @return Collection<int, User> everyone with a site on the older plan */
    public function customers(): Collection
    {
        return User::query()->whereHas('sites', fn ($sites) => $sites->whereNotIn('billing_status', WorkspaceBilling::NOT_PER_SITE))->orderBy('name')->get();
    }

    /**
     * What the customer pays now, what they would pay, and what stands in the way. Reads Stripe and changes nothing.
     *
     * @return array{user: User, workspace: Workspace|null, workspaces: int, sites: Collection<int, Site>, before: list<array{0: string, 1: string|null, 2: int|null}>, beforePence: int, after: list<array{0: string, 1: string|null, 2: int|null}>, afterPence: int|null, plan: Plan|null, servers: Collection<int, Server>, startsAt: Carbon|null, subscribed: bool, steps: list<array{key: string, title: string, detail: string, done: bool}>, opened: bool}
     */
    public function preview(User $user): array
    {
        $sites = $user->sites()->with(['server', 'team'])->whereNotIn('billing_status', ['server', 'cancelled'])->orderBy('name')->get();
        $teams = $sites->map(fn (Site $site): int => (int) $site->team_id)->unique();
        $team = $sites->first()?->team;
        $workspace = $teams->count() === 1 ? ($team !== null ? Workspace::forTeam($team) : Workspace::forUser($user)) : null;
        $billable = $sites->whereIn('billing_status', LivePlanSubscriptionService::BILLABLE_STATUSES);
        $listPence = config()->integer('lifna.base_price_pence', 2500);

        $before = [];
        $beforePence = $billable->count() * $listPence;
        if ($billable->isNotEmpty()) {
            $before[] = [$billable->count() . ' ' . str('site')->plural($billable->count()) . ' on the per-site plan', '£' . number_format($listPence / 100, 2) . ' each', $beforePence];
        }
        if ($sites->count() > $billable->count()) {
            $unpaid = $sites->count() - $billable->count();
            $before[] = [$unpaid . ' ' . str('site')->plural($unpaid) . ' not being charged', 'On a per-site trial, or never went live', 0];
        }
        foreach ($billable as $site) {
            $deal = $this->deals->effectiveFor($site);
            $off = $deal instanceof BillingDeal ? ($deal->isFree() ? $listPence : $deal->discountPence($listPence)) : 0;
            if ($deal instanceof BillingDeal && $off > 0) {
                $before[] = ['Discount on ' . $site->name, $deal->label() . ($deal->ends_at !== null ? ', until ' . $deal->ends_at->format('j M Y') : ', no end date'), -$off];
                $beforePence -= $off;
            }
        }

        $discounted = $beforePence < $billable->count() * $listPence;

        // The machines these sites run on now that the customer already holds. Anything else has to be given a server.
        $serverIds = Environment::query()->whereIn('site_id', $sites->modelKeys())->where('type', '!=', 'update')->pluck('server_id', 'id');
        $servers = Server::query()->with(['workspace', 'user'])->whereIn('id', $serverIds->filter()->unique()->values())->where('user_id', $user->id)->where('status', '!=', 'revoked')->orderBy('name')->get();
        $homeless = Environment::query()->whereIn('site_id', $sites->modelKeys())->where('type', '!=', 'update')
            ->where(fn ($query) => $query->whereNull('server_id')->orWhereNotIn('server_id', $servers->modelKeys()))->distinct()->count('site_id');
        $offline = $servers->filter(fn (Server $server): bool => $server->status !== 'active');
        // Servers already in the workspace count towards the plan as well.
        $held = $workspace instanceof Workspace ? $workspace->servers()->where('status', '!=', 'revoked')->whereNotIn('id', $servers->modelKeys())->count() : 0;
        $needed = $servers->count() + $held + ($homeless > 0 ? 1 : 0);
        // An allowance agreed for this workspace stands in for a plan that is large enough.
        $plan = $this->plans->recommendedFor($needed) ?? (($workspace->approved_servers ?? 0) >= $needed ? $this->plans->largest() : null);
        $planPence = $workspace->approved_price_pence ?? $plan?->pricePence;

        // Today with the management fee, and afterwards on the terms every workspace plan has.
        $terms = FeeTerms::for($user);
        $planTerms = config()->boolean('lifna.plans.management_fee', false) ? $terms : $terms->withoutManagementFee();
        $serverPence = $servers->map(fn (Server $server): ?int => $this->prices->pence($server, $planTerms));
        foreach ($servers as $server) {
            $now = $this->prices->pence($server);
            $before[] = [$server->name, $server->costIsPassedThrough() ? $server->providerLabel() . ', billed through Lifna, with any Lifna fee' : 'Their own server, billed by its provider', $now];
            $beforePence += (int) $now;
        }
        $after = [[$plan->label ?? 'No plan is large enough', $needed . ' ' . str('server')->plural($needed), $plan instanceof Plan ? $planPence : null]];
        foreach ($servers as $index => $server) {
            $after[] = [$server->name, $server->costIsPassedThrough() ? $server->providerLabel() . ', billed through Lifna' : 'Their own server, billed by its provider', $serverPence[$index]];
        }
        if ($homeless > 0) {
            $after[] = ['A server of their own', "For {$homeless} " . str('site')->plural($homeless) . ' on shared hosting. The price depends on what they choose', null];
        }
        // A discount on the account goes on to the new plan. One that is on a site, or an agency's, stays behind.
        $deal = $workspace instanceof Workspace ? $this->deals->forWorkspace($workspace) : null;
        if ($deal instanceof BillingDeal && $planPence !== null) {
            $off = $deal->discountPence($planPence);
            $after[] = ['Discount', $deal->label(), -$off];
            $planPence -= $off;
        } elseif ($discounted) {
            $after[] = ['Discount', 'Does not carry over. Move it to the account under Billing deals, or agree this with the customer', null];
        }

        [$startsAt, $known, $subscribed] = $this->paidUntil($user);
        $overdue = $sites->whereIn('billing_status', ['past_due', 'restricted', 'suspended']);
        $agreed = $workspace instanceof Workspace && $workspace->billingEvents()->where('reference', $this->agreementReference($user))->exists();
        $moveIn = $servers->filter(fn (Server $server): bool => $server->workspace_id !== $workspace?->id);

        $names = fn (Collection $models): string => Arr::join(array_filter($models->pluck('name')->all(), is_string(...)), ', ', ' and ');

        $steps = [
            ['key' => 'one_workspace', 'title' => 'Their sites are in one workspace', 'done' => $teams->count() === 1,
                'detail' => $teams->count() === 1 && $workspace instanceof Workspace ? 'All in ' . $workspace->name() : "They are in {$teams->count()} workspaces, and each needs its own plan. Bring them together first"],
            ['key' => 'agreed', 'title' => 'The customer agrees to the new price', 'done' => $agreed, 'detail' => $agreed ? 'Recorded in the workspace’s history' : 'Not recorded yet'],
            ['key' => 'servers', 'title' => 'Every site runs on a server of theirs', 'done' => $homeless === 0 && $offline->isEmpty() && $servers->isNotEmpty(),
                'detail' => match (true) {
                    $homeless > 0 => "{$homeless} " . str('site')->plural($homeless) . ' still on shared hosting. Domains, backups and history move with a site',
                    $offline->isNotEmpty() => $names($offline) . ' is not online',
                    $servers->isEmpty() => 'They have no server yet',
                    default => $names($servers),
                }],
            ['key' => 'nothing_due', 'title' => 'Nothing is owed on the older plan', 'done' => $overdue->isEmpty(),
                'detail' => $overdue->isEmpty() ? 'No payment is overdue' : 'Payment is overdue for ' . $names($overdue)],
            ['key' => 'paid_until', 'title' => 'The date the older plan is paid up to is known', 'done' => $known,
                'detail' => $known ? ($startsAt instanceof Carbon ? 'Until ' . $startsAt->format('j M Y') . '. The new plan starts charging then, so no day is paid twice' : 'Nothing is paid in advance, so the new plan can start straight away') : 'Stripe could not be read. Try again before going further'],
            ['key' => 'plan', 'title' => 'A plan covers their servers', 'done' => $plan instanceof Plan, 'detail' => $plan instanceof Plan ? "{$plan->label}, {$plan->serversLabel()}" : 'Agree a larger allowance on their workspace first'],
        ];

        return [
            'user' => $user, 'workspace' => $workspace, 'workspaces' => $teams->count(), 'sites' => $sites,
            'before' => $before, 'beforePence' => max(0, $beforePence), 'after' => $after,
            'afterPence' => $plan instanceof Plan && $homeless === 0 ? $planPence + $serverPence->reduce(fn (int $sum, ?int $pence): int => $sum + (int) $pence, 0) : null,
            'plan' => $plan, 'servers' => $moveIn->values(), 'startsAt' => $startsAt, 'subscribed' => $subscribed, 'steps' => $steps,
            'opened' => $workspace?->moving_user_id === $user->id,
        ];
    }

    /** Keeps how and when the customer agreed. Doing it twice keeps the first. */
    public function recordAgreement(User $user, User $by, string $how): void
    {
        $workspace = $this->preview($user)['workspace'] ?? throw new WorkspaceBillingException('Bring their sites into one workspace first.');
        app(WorkspaceSubscriptions::class)->record($workspace, 'move_agreed', "Agreed to move to a workspace plan: {$how}", $by, $this->agreementReference($user));
    }

    /**
     * Puts their servers in the workspace and lets them start the new plan. The older plan is untouched until they do.
     * Safe to run again.
     */
    public function open(User $user, User $by): Workspace
    {
        if (! self::switchedOn()) {
            throw new WorkspaceBillingException('Moves are switched off on this install.');
        }
        if (! $this->plans->billingEnabled()) {
            throw new WorkspaceBillingException('Workspace plans are switched off on this install.');
        }
        $preview = $this->preview($user);
        $missing = array_column(array_filter($preview['steps'], fn (array $step): bool => ! $step['done']), 'title');
        $workspace = $preview['workspace'];
        if ($missing !== [] || ! $workspace instanceof Workspace) {
            throw new WorkspaceBillingException('Not ready yet: ' . implode('; ', $missing) . '.');
        }
        if ($preview['opened']) {
            return $workspace;
        }

        return DB::transaction(function () use ($user, $by, $workspace, $preview): Workspace {
            foreach ($preview['servers'] as $server) {
                $server->update(['workspace_id' => $workspace->id]);
            }
            $workspace->update(['moving_user_id' => $user->id, 'plan_starts_at' => $preview['startsAt']]);
            app(WorkspaceSubscriptions::class)->record($workspace, 'move_opened', 'Can now start a workspace plan in place of the per-site plan', $by);

            return $workspace;
        });
    }

    /** Called when the workspace's new plan has started. The older subscription is left to run out, with nothing refunded or charged. */
    public function finish(Workspace $workspace): void
    {
        $user = User::find($workspace->moving_user_id);
        if (! $user instanceof User) {
            return;
        }
        $user->sites()->where('team_id', $workspace->team_id)->whereNotIn('billing_status', ['server', 'cancelled'])->update(['billing_status' => 'server', 'trial_ends_at' => null]);
        // With no per-site plan left to count, this cancels the older subscription at the end of its paid period.
        $this->livePlan->sync($user);
        $older = $user->subscription('default')?->refresh();
        if ($older !== null && $older->active() && ! $older->onGracePeriod()) {
            // Add-ons, or a price this install doesn't know. A person has to end it, or the customer pays twice.
            Log::critical('Older per-site subscription is still running after a move', ['user' => $user->id, 'workspace' => $workspace->id]);
            app(WorkspaceSubscriptions::class)->record($workspace, 'needs_attention', 'The per-site subscription is still running in Stripe', null, "move-unfinished:{$user->id}");

            return;
        }
        $workspace->update(['moving_user_id' => null]);
        app(WorkspaceSubscriptions::class)->record($workspace, 'move_finished', 'Moved from the per-site plan', null, "move-finished:{$user->id}");
    }

    private function agreementReference(User $user): string
    {
        return "move-agreed:{$user->id}";
    }

    /** @return array{0: Carbon|null, 1: bool, 2: bool} the date paid up to, whether it could be read, and whether they pay at all */
    private function paidUntil(User $user): array
    {
        $subscription = $user->subscription('default');
        if ($subscription === null || ! $user->subscribed('default')) {
            return [null, true, false];
        }
        try {
            $end = $subscription->asStripeSubscription()->current_period_end;
        } catch (\Throwable $e) {
            report($e);

            return [null, false, true];
        }

        return [Carbon::createFromTimestamp((int) $end), true, true];
    }
}
