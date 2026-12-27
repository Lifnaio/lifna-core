<?php

declare(strict_types=1);

namespace App\Http\Controllers\Demo;

use App\Enums\BillingInterval;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\Plan;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\Demo\DemoMode;
use App\Services\Demo\SimulatedSubscriptionGateway;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The pages Stripe would show, on a demo install only. No card is asked for and nothing is charged. */
class DemoPaymentController extends Controller
{
    public function __construct(
        private readonly PlanCatalogue $plans,
        private readonly SimulatedSubscriptionGateway $gateway,
        private readonly WorkspaceSubscriptions $subscriptions,
    ) {}

    public function checkout(Request $request, Workspace $workspace, string $plan): View
    {
        return view('demo.payment', ['workspace' => $workspace, 'plan' => $this->guard($request, $workspace, $plan), 'launchMonths' => $request->integer('launch'), 'billing' => $this->billing($request), 'action' => $request->fullUrl()]);
    }

    public function pay(Request $request, Workspace $workspace, string $plan): RedirectResponse
    {
        $target = $this->guard($request, $workspace, $plan);
        if ($request->input('card') === 'declined') {
            return to_route('workspace.subscription')->with('error', 'The card was declined, so no plan was started. Nothing was charged.');
        }
        $current = $workspace->subscription();
        if (! $current instanceof WorkspaceSubscription || ! $current->isPaid() || $current->hasEnded()) {
            $this->subscriptions->sync($this->gateway->startPaid($workspace, $target, $request->integer('trial'), $request->integer('launch'), $this->billing($request)));
            $this->subscriptions->record($workspace, 'plan_started', "Started {$target->label}", $this->person($request));
        }

        return to_route('workspace.overview', ['started' => 1]);
    }

    private function billing(Request $request): BillingInterval
    {
        return BillingInterval::tryFrom($request->string('billing')->toString()) ?? BillingInterval::Month;
    }

    public function portal(Request $request, Workspace $workspace): View
    {
        $this->guard($request, $workspace);

        return view('demo.portal', ['workspace' => $workspace, 'subscription' => $workspace->subscription(), 'invoices' => $this->gateway->invoices($workspace), 'action' => $request->fullUrl()]);
    }

    public function settle(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->guard($request, $workspace);
        $subscription = $workspace->subscription();
        if ($subscription instanceof WorkspaceSubscription && $subscription->past_due_since !== null) {
            $this->subscriptions->sync($this->gateway->settle($subscription));
            $this->subscriptions->record($workspace, 'payment_recovered', 'The unpaid invoice was paid', $this->person($request));
        }

        return to_route('workspace.overview')->with('success', 'The invoice is paid.');
    }

    private function guard(Request $request, Workspace $workspace, string $plan = ''): Plan
    {
        $found = $plan === '' ? $this->plans->all()[0] : $this->plans->find($plan);
        abort_unless(DemoMode::enabled() && $found instanceof Plan && $workspace->roleOf($this->person($request))?->canManageMembers() === true, 404);

        return $found;
    }

    private function person(Request $request): User
    {
        return $this->signedInUser($request);
    }
}
