<?php

declare(strict_types=1);

namespace App\Http\Controllers\Workspaces;

use App\Enums\BillingInterval;
use App\Enums\TeamRole;
use App\Enums\WorkspaceBillingState;
use App\Exceptions\WorkspaceBillingException;
use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\StripeFailure;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\CurrentTeam;
use App\Services\Legal\TermsAcceptance;
use App\Services\WorkspaceBillingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;

/** The current workspace's plan. Everyone in it can look; WorkspaceSubscriptions checks who may change it. */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly CurrentTeam $currentTeam,
        private readonly PlanCatalogue $plans,
        private readonly WorkspaceBilling $billing,
        private readonly WorkspaceOverview $overview,
        private readonly WorkspaceSubscriptions $subscriptions,
        private readonly SubscriptionGateway $gateway,
        private readonly StripeFailure $failure,
        private readonly TermsAcceptance $terms,
    ) {}

    public function overview(Request $request): View|RedirectResponse
    {
        $workspace = $this->workspace($request);
        if (! $this->applies($workspace)) {
            return to_route('workspace.usage');
        }
        $this->allowStripe($request, WorkspaceBillingService::PORTAL_ORIGIN);

        return view('workspace.overview', [...$this->overview->for($workspace), ...$this->abilities($request, $workspace), 'justPaid' => $request->boolean('started')]);
    }

    public function show(Request $request): View|RedirectResponse
    {
        $workspace = $this->workspace($request);
        if (! $this->applies($workspace)) {
            return to_route('workspace.billing');
        }
        $this->allowStripe($request, WorkspaceBillingService::CHECKOUT_ORIGIN);

        $overview = $this->overview->for($workspace);
        $yearly = $this->plans->soldYearly();
        $running = $overview['subscription']?->isPaid() === true && ! $overview['subscription']->hasEnded() ? $overview['subscription']->billing_interval : null;

        return view('workspace.subscription', [
            ...$overview,
            ...$this->abilities($request, $workspace),
            'plans' => $this->plans->onSale(),
            // Shown to someone already paying yearly even if it is no longer sold, so their own plan is on the page.
            'soldYearly' => $yearly || $running === BillingInterval::Year,
            'billing' => ($yearly ? $this->interval($request) : null) ?? $running ?? BillingInterval::Month,
            'yearlySaving' => $this->plans->yearlySaving(),
            'yearlyRefusal' => $running === BillingInterval::Year ? null : $this->subscriptions->yearlyRefusal($workspace),
            'checkoutOpen' => $this->plans->checkoutOpen(),
            'launchMonths' => $this->subscriptions->launchMonths($workspace),
            'taxNote' => $this->plans->taxNote(),
            'trialNeedsCard' => $this->plans->trialNeedsCard(),
            'trialDays' => $this->subscriptions->trialRefusal($workspace, $this->signedInUser($request)) === null ? $this->plans->trialDays() : 0,
            'history' => $workspace->billingEvents()->with('user')->whereNotIn('type', ['invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created'])->latest('id')->limit(20)->get(),
        ]);
    }

    public function infrastructure(Request $request): View|RedirectResponse
    {
        $workspace = $this->workspace($request);
        if (! $this->applies($workspace)) {
            return to_route('servers.index');
        }

        return view('workspace.infrastructure', [...$this->overview->for($workspace), ...$this->abilities($request, $workspace)]);
    }

    public function trial(Request $request): RedirectResponse
    {
        // Always the smallest plan; a bigger one starts with a purchase.
        $plan = $this->plans->onSale()[0] ?? null;
        abort_unless($plan instanceof Plan, 404);
        if ($this->plans->trialNeedsCard()) {
            return $this->checkout($request, $plan->key);
        }
        $this->validateTerms($request);
        $this->subscriptions->startTrial($this->workspace($request), $plan, $this->signedInUser($request));
        $this->terms->record($this->signedInUser($request));

        return to_route('workspace.setup')->with('success', "Your {$this->plans->trialDays()}-day trial has started.");
    }

    public function checkout(Request $request, string $plan): RedirectResponse
    {
        $target = $this->plan($plan);
        $this->validateTerms($request);
        try {
            $url = $this->subscriptions->checkout(
                $this->workspace($request),
                $target,
                $this->signedInUser($request),
                route('workspace.overview', ['started' => 1]),
                route('workspace.subscription'),
                $this->interval($request) ?? BillingInterval::Month,
            );
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        $this->terms->record($this->signedInUser($request));

        return redirect()->away($url);
    }

    /** Shows what a change costs and when it happens. Nothing changes until it is confirmed. */
    public function preview(Request $request, string $plan): View|RedirectResponse
    {
        $workspace = $this->workspace($request);
        $target = $this->plan($plan);
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription || ! $subscription->isPaid() || $subscription->hasEnded()) {
            return to_route('workspace.subscription');
        }
        $interval = $this->interval($request) ?? $subscription->billing_interval;
        $data = [...$this->overview->for($workspace), 'target' => $target, 'billing' => $interval, 'switches' => $interval !== $subscription->billing_interval, 'samePlan' => $target->key === $subscription->plan_key];

        try {
            $preview = $this->subscriptions->preview($workspace, $target, $this->signedInUser($request), $interval);
        } catch (WorkspaceBillingException $e) {
            return to_route('workspace.subscription')->with('error', $e->getMessage());
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        return $preview instanceof \App\Services\Billing\Workspaces\PlanChangePreview
            ? view('workspace.move-up', [...$data, 'preview' => $preview])
            : view('workspace.move-down', [...$data, 'mustRemove' => max(0, $data['used'] - ($workspace->approved_servers ?? $target->servers))]);
    }

    public function change(Request $request, string $plan): RedirectResponse
    {
        $data = $request->validate(['proration_date' => ['nullable', 'integer']]);
        $target = $this->plan($plan);
        try {
            $subscription = $this->subscriptions->change($this->workspace($request), $target, $this->signedInUser($request), isset($data['proration_date']) ? (int) $data['proration_date'] : null, $this->interval($request));
        } catch (CardException) {
            return to_route('workspace.subscription')->with('error', 'Your card was declined, so nothing has changed. Update your card and try again.');
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        $samePlan = $subscription->plan_key === $target->key;

        return to_route('workspace.overview')->with('success', match (true) {
            $subscription->next_plan_at === null => "You are now on {$target->label}, paid {$subscription->billing_interval->adverb()}.",
            $samePlan => "You switch to {$subscription->next_billing_interval?->adverb()} billing on {$subscription->next_plan_at->format('j M Y')}. Nothing changes before then.",
            default => "You move to {$target->label} on {$subscription->next_plan_at->format('j M Y')}. Nothing changes before then.",
        });
    }

    public function confirmCancel(Request $request): View|RedirectResponse
    {
        $workspace = $this->workspace($request);
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription || ! $subscription->isPaid() || $subscription->hasEnded() || $subscription->cancels_at !== null) {
            return to_route('workspace.subscription');
        }
        abort_unless($workspace->roleOf($this->signedInUser($request)) === TeamRole::Owner, 403, 'Only an owner can cancel the plan.');

        return view('workspace.cancel', [...$this->overview->for($workspace), 'graceDays' => $this->plans->graceDays()]);
    }

    public function cancel(Request $request): RedirectResponse
    {
        try {
            $subscription = $this->subscriptions->cancel($this->workspace($request), $this->signedInUser($request));
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        return to_route('workspace.overview')->with('success', 'Your plan is cancelled' . ($subscription->cancels_at === null ? '.' : " and stays on until {$subscription->cancels_at->format('j M Y')}."));
    }

    /** Undoes a cancellation or a booked change. */
    public function keep(Request $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        $user = $this->signedInUser($request);
        try {
            $subscription = $workspace->subscription()?->cancels_at !== null
                ? $this->subscriptions->resume($workspace, $user)
                : $this->subscriptions->keepCurrentPlan($workspace, $user);
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        return to_route('workspace.overview')->with('success', 'You are staying on ' . ($this->plans->find($subscription->plan_key)->label ?? 'your plan') . '.');
    }

    public function portal(Request $request): RedirectResponse
    {
        $workspace = $this->workspace($request);
        abort_unless($this->canManage($request, $workspace), 403);
        try {
            $url = $this->gateway->portalUrl($workspace, route('workspace.overview'));
        } catch (ApiErrorException $e) {
            return $this->stripeFailed($request, $e);
        }

        return redirect()->away($url);
    }

    private function validateTerms(Request $request): void
    {
        $request->validate(['terms_accepted' => ['accepted']], ['terms_accepted.accepted' => 'Agree to the terms before you choose a plan.']);
    }

    private function workspace(Request $request): Workspace
    {
        return $this->currentTeam->workspace($this->signedInUser($request));
    }

    private function applies(Workspace $workspace): bool
    {
        return $workspace->moving_user_id !== null || $this->billing->state($workspace) !== WorkspaceBillingState::NotApplied;
    }

    private function plan(string $key): Plan
    {
        $plan = $this->plans->find($key);
        abort_unless($plan instanceof Plan, 404);

        return $plan;
    }

    private function interval(Request $request): ?BillingInterval
    {
        $billing = $request->input('billing');

        return is_string($billing) ? BillingInterval::tryFrom($billing) : null;
    }

    private function canManage(Request $request, Workspace $workspace): bool
    {
        return $workspace->roleOf($this->signedInUser($request))?->canManageMembers() === true;
    }

    /** @return array{canManage: bool, canCancel: bool} */
    private function abilities(Request $request, Workspace $workspace): array
    {
        return [
            'canManage' => $this->canManage($request, $workspace),
            'canCancel' => $workspace->roleOf($this->signedInUser($request)) === TeamRole::Owner,
        ];
    }

    /** A form that redirects to Stripe needs its address in the page's form-action, or the browser drops it silently. */
    private function allowStripe(Request $request, string $origin): void
    {
        $request->attributes->set('csp_form_action', $origin);
    }

    private function stripeFailed(Request $request, ApiErrorException $e): RedirectResponse
    {
        $this->failure->log($e, ['doing' => $request->route()?->getName(), 'workspace' => $this->workspace($request)->id]);

        return to_route('workspace.subscription')->with('error', $this->failure->message($e, $this->signedInUser($request)));
    }
}
