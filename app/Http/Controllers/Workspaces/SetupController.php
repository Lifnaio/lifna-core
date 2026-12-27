<?php

declare(strict_types=1);

namespace App\Http\Controllers\Workspaces;

use App\Enums\BillingInterval;
use App\Enums\WorkspaceBillingState;
use App\Http\Controllers\Controller;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\BillingDealResolver;
use App\Services\CurrentTeam;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerSizeGuide;
use App\Services\WorkspaceBillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The first steps of a new workspace: a plan, a server, a website. Opening it starts and buys nothing. */
class SetupController extends Controller
{
    /** What the calculator knew about the visitor. Only used to pre-select, never to price anything. */
    public const array PREFERENCES = ['plan', 'servers', 'provider', 'billing'];

    public function __invoke(Request $request, CurrentTeam $currentTeam, WorkspaceBilling $billing, WorkspaceSubscriptions $subscriptions, PlanCatalogue $plans, ServerCatalogue $catalogue): View|RedirectResponse
    {
        $user = $this->signedInUser($request);
        $workspace = $currentTeam->workspace($user);
        $state = $billing->state($workspace);
        if ($state === WorkspaceBillingState::NotApplied) {
            return to_route('sites.index');
        }
        if ($request->hasAny(self::PREFERENCES)) {
            // Switching between monthly and yearly on the page must not lose what the calculator said.
            $request->session()->put('setup_preferences', [...(array) $request->session()->get('setup_preferences', []), ...static::preferences($request)]);
        }
        $preferences = (array) $request->session()->get('setup_preferences', []);

        if ($state === WorkspaceBillingState::NoPlan) {
            $servers = is_numeric($preferences['servers'] ?? null) ? max(1, (int) $preferences['servers']) : null;
            $request->attributes->set('csp_form_action', WorkspaceBillingService::CHECKOUT_ORIGIN);

            return view('workspace.setup-plan', [
                'workspace' => $workspace,
                'plans' => $plans->onSale(),
                'soldYearly' => $plans->soldYearly(),
                'billing' => $plans->soldYearly() && ($preferences['billing'] ?? null) === 'year' ? BillingInterval::Year : BillingInterval::Month,
                'yearlySaving' => $plans->yearlySaving(),
                'yearlyRefusal' => $subscriptions->yearlyRefusal($workspace),
                'suggested' => $plans->find(is_string($preferences['plan'] ?? null) ? $preferences['plan'] : null) ?? ($servers !== null ? $plans->recommendedFor($servers) : null),
                'servers' => $servers,
                'used' => $workspace->approved_servers !== null ? 0 : $billing->serversUsed($workspace),
                'checkoutOpen' => $plans->checkoutOpen(),
                'trialPlan' => $plans->onSale()[0] ?? null,
                'trialDays' => $subscriptions->trialRefusal($workspace, $user) === null ? $plans->trialDays() : 0,
                'trialNeedsCard' => $plans->trialNeedsCard(),
                'launchMonths' => $subscriptions->launchMonths($workspace),
                'taxNote' => $plans->taxNote(),
                'deal' => app(BillingDealResolver::class)->forWorkspace($workspace),
                'canManage' => $workspace->roleOf($user)?->canManageMembers() === true,
            ]);
        }
        if ($billing->serversUsed($workspace) > 0) {
            return to_route('sites.create');
        }

        return view('workspace.setup-server', [
            'workspace' => $workspace,
            'onTrial' => $state === WorkspaceBillingState::Trial,
            'limit' => $billing->serverLimit($workspace),
            'provider' => $preferences['provider'] ?? null,
            'profiles' => app(ServerSizeGuide::class)->profiles(),
            'allowConnect' => $catalogue->customersMayConnect(),
            'providers' => array_filter($catalogue->customerProviders(), fn (array $provider): bool => $provider['available']),
        ]);
    }

    /** @return array<string, string|int> */
    public static function preferences(Request $request): array
    {
        $provider = $request->input('provider');
        $plan = $request->input('plan');
        $servers = $request->input('servers');

        return array_filter([
            'plan' => is_string($plan) && app(PlanCatalogue::class)->find($plan) !== null ? $plan : null,
            'servers' => is_numeric($servers) && (int) $servers > 0 ? min(999, (int) $servers) : null,
            'billing' => BillingInterval::tryFrom(is_string($request->input('billing')) ? $request->input('billing') : '')?->value,
            'provider' => is_string($provider) && in_array($provider, app(ServerCatalogue::class)->customerChoices(), true) ? $provider : null,
        ], fn (string|int|null $value): bool => $value !== null);
    }
}
