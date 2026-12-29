<?php

namespace App\Http\Controllers;

use App\Enums\WorkspaceBillingState;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\ServerMonthlyPrice;
use App\Services\Billing\Workspaces\BillingDetails;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\BillingDealResolver;
use App\Services\CurrentTeam;
use App\Services\LivePlanSubscriptionService;
use App\Services\WorkspaceBillingService;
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

        $workspace = $this->currentTeam->workspace($user);
        $state = app(WorkspaceBilling::class)->state($workspace);

        return view('workspace.usage', [
            'team' => $this->currentTeam->for($user),
            'summary' => $this->spend->summarise($sites),
            'serverCosts' => $this->spend->serverCosts($servers, $sites),
            'subscriptionCost' => $state === WorkspaceBillingState::NotApplied ? null : app(WorkspaceOverview::class)->subscriptionThisMonth($workspace),
            'portalAvailable' => filled(config('cashier.secret')),
            'moveReady' => $workspace->moving_user_id !== null,
            'workspacePlan' => $state !== WorkspaceBillingState::NotApplied,
            'needsPlan' => $state === WorkspaceBillingState::NoPlan && $workspace->roleOf($user)?->canManageMembers() === true,
        ]);
    }

    public function billing(Request $request, WorkspaceBillingService $billing, LivePlanSubscriptionService $livePlan, BillingDealResolver $deals, PlanCatalogue $plans, WorkspaceBilling $workspaceBilling, SubscriptionGateway $gateway, ServerMonthlyPrice $prices): View
    {
        $user = $this->signedInUser($request);
        $workspace = $this->currentTeam->workspace($user);
        if ($workspaceBilling->state($workspace) !== WorkspaceBillingState::NotApplied) {
            return $this->workspaceInvoices($request, $workspace, $user, $billing, $gateway);
        }
        $billing->refreshCard($user);
        // Cashier bills the person who owns each site, so this page is about their own subscription, across every team.
        $sites = $user->sites()->with(['server', 'primaryDomain'])->orderBy('name')->get();

        // The portal form posts to us and we redirect to Stripe; form-action covers that redirect,
        // and without this the browser drops it silently.
        $request->attributes->set('csp_form_action', WorkspaceBillingService::PORTAL_ORIGIN);

        $summary = $this->spend->summarise($sites);
        $servers = Server::ownedBy($user)->where('status', '!=', 'revoked')->orderBy('name')->get();
        $managedServers = $servers->count();

        return view('workspace.billing', [
            'team' => $this->currentTeam->for($user),
            'user' => $user,
            'summary' => $summary,
            'invoices' => $billing->invoices($user),
            'subscribed' => $user->subscribed('default'),
            'billableSites' => $livePlan->billableSiteCount($user),
            'plans' => $plans->onSale(),
            'planPricesConfirmed' => $plans->pricesConfirmed(),
            'recommendedPlan' => $managedServers > 0 ? $plans->recommendedFor($managedServers) : null,
            'managedServers' => $managedServers,
            'servers' => $servers,
            'serverPrices' => $servers->mapWithKeys(fn (Server $server): array => [$server->id => $prices->pence($server)])->all(),
            'deals' => $deals->summaryFor($user),
            'portalAvailable' => filled(config('cashier.secret')),
            'moveReady' => $this->currentTeam->workspace($user)->moving_user_id !== null,
        ]);
    }

    private function workspaceInvoices(Request $request, Workspace $workspace, User $user, WorkspaceBillingService $billing, SubscriptionGateway $gateway): View
    {
        $canManage = $workspace->roleOf($user)?->canManageMembers() === true;
        $request->attributes->set('csp_form_action', WorkspaceBillingService::PORTAL_ORIGIN);
        try {
            $invoices = $canManage ? $gateway->invoices($workspace) : [];
        } catch (\Throwable $e) {
            report($e);
            $invoices = null;
        }
        $details = null;
        $detailsFailed = false;
        try {
            $details = $canManage ? $gateway->billingDetails($workspace) : null;
        } catch (\Throwable $e) {
            report($e);
            $detailsFailed = true;
        }
        if ($details instanceof BillingDetails) {
            // Our copy misses a card changed at Stripe, and the other billing pages show it.
            $workspace->update(['pm_type' => $details->paymentType, 'pm_last_four' => $details->cardLastFour]);
        }
        $cardFormKey = $details instanceof BillingDetails ? $gateway->cardFormKey() : null;
        $request->attributes->set('csp_stripe_js', $cardFormKey !== null);

        return view('workspace.invoices', [
            'details' => $details,
            'detailsFailed' => $detailsFailed,
            'cardFormKey' => $cardFormKey,
            'workspace' => $workspace,
            'canManage' => $canManage,
            'invoices' => $invoices,
            // Bills from before the workspace had a plan went to the person, on their own card.
            'personalInvoices' => $user->hasStripeId() ? $billing->invoices($user) : [],
            'subscription' => $workspace->subscription(),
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
