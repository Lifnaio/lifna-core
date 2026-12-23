<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Team;
use App\Services\BillingDealResolver;
use App\Services\CurrentTeam;
use App\Services\LivePlanSubscriptionService;
use App\Services\WorkspaceBillingService;
use App\Services\WorkspacePlans;
use App\Services\WorkspaceSpendService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WorkspaceController extends Controller
{
    public function __construct(
        private readonly CurrentTeam $currentTeam,
        private readonly WorkspaceSpendService $spend,
    ) {}

    public function members(Request $request): RedirectResponse|View
    {
        $team = $this->currentTeam->for($this->signedInUser($request));

        if ($team instanceof Team) {
            return redirect()->route('teams.show', $team);
        }

        return view('workspace.members', [
            'teams' => $this->signedInUser($request)->teams()->orderBy('name')->get(),
        ]);
    }

    public function usage(Request $request): View
    {
        $user = $this->signedInUser($request);
        $sites = $this->currentTeam->sites($user)->with(['server', 'primaryDomain'])->orderBy('name')->get();

        // The owner's servers that run these sites carry their own monthly price, so they belong in the estimate. A site
        // on a formerly pooled server names it only on its environments.
        $serverIds = $sites->pluck('server_id')
            ->merge(Environment::query()->whereIn('site_id', $sites->modelKeys())->pluck('server_id'))
            ->filter()->unique();
        $servers = Server::ownedBy($user)
            ->where('status', '!=', 'revoked')
            ->whereNotNull('monthly_price_pence')
            ->whereIn('id', $serverIds)
            ->orderBy('name')
            ->get();

        $request->attributes->set('csp_form_action', WorkspaceBillingService::PORTAL_ORIGIN);

        return view('workspace.usage', [
            'team' => $this->currentTeam->for($user),
            'summary' => $this->spend->summarise($sites),
            'servers' => $servers,
            'portalAvailable' => filled(config('cashier.secret')),
        ]);
    }

    public function billing(Request $request, WorkspaceBillingService $billing, LivePlanSubscriptionService $livePlan, BillingDealResolver $deals, WorkspacePlans $plans): View
    {
        $user = $this->signedInUser($request);
        // Cashier bills the person who owns each site, so this page is about their own subscription, across every team.
        $sites = $user->sites()->with(['server', 'primaryDomain'])->orderBy('name')->get();

        // The portal form posts to us and we redirect to Stripe; form-action covers that redirect,
        // and without this the browser drops it silently.
        $request->attributes->set('csp_form_action', WorkspaceBillingService::PORTAL_ORIGIN);

        $summary = $this->spend->summarise($sites);
        // Workspace plans count production sites however each one is paid for today.
        $planSites = $summary['rows']->where('gone_live', true)->count();

        return view('workspace.billing', [
            'team' => $this->currentTeam->for($user),
            'user' => $user,
            'summary' => $summary,
            'invoices' => $billing->invoices($user),
            'subscribed' => $user->subscribed('default'),
            'billableSites' => $livePlan->billableSiteCount($user),
            'plans' => $plans->tiers(),
            'planPricesConfirmed' => $plans->pricesConfirmed(),
            'recommendedPlan' => $planSites > 0 ? $plans->recommendedFor($planSites) : null,
            'planSites' => $planSites,
            'deals' => $deals->summaryFor($user),
            'portalAvailable' => filled(config('cashier.secret')),
        ]);
    }

    public function billingPortal(Request $request, WorkspaceBillingService $billing): RedirectResponse
    {
        abort_unless(filled(config('cashier.secret')), 404);

        try {
            $url = $billing->portalUrl($this->signedInUser($request), route('workspace.billing'));
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('workspace.billing')->with('error', $billing->portalErrorMessage($e));
        }

        return redirect()->away($url);
    }
}
