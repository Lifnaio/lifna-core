<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\WorkspaceBillingState;
use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class AdminWorkspaceController extends Controller
{
    private const int PER_PAGE = 30;

    public function __construct(private readonly WorkspaceOverview $overview, private readonly PlanCatalogue $plans) {}

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:' . implode(',', array_column(WorkspaceBillingState::cases(), 'value'))],
            'plan' => ['nullable', 'string', 'max:40'],
        ]);
        $search = trim((string) ($filters['q'] ?? ''));
        $workspaces = Workspace::query()->with(['user', 'team'])
            ->where(fn ($query) => $query->whereHas('subscriptions')->orWhereHas('servers', fn ($servers) => $servers->where('status', '!=', 'revoked'))->orWhereNotNull('approved_by_id'))
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->whereHas('team', fn ($team) => $team->where('name', 'like', "%{$search}%")->orWhereHas('members', fn ($member) => $member->where('email', 'like', "%{$search}%")))
                ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))))
            ->latest('id')->get();

        // A state depends on dates and settings, so it is worked out here rather than in the query.
        $rows = $workspaces->map(fn (Workspace $workspace): array => $this->overview->for($workspace));
        $counts = $rows->countBy(fn (array $row): string => $row['state']->value);
        $shown = $rows
            ->when(isset($filters['status']), fn ($all) => $all->filter(fn (array $row): bool => $row['state']->value === $filters['status']))
            ->when(isset($filters['plan']), fn ($all) => $all->filter(fn (array $row): bool => $row['subscription']?->plan_key === $filters['plan']))->values();
        $page = LengthAwarePaginator::resolveCurrentPage();

        return view('admin.workspaces.index', [
            'rows' => new LengthAwarePaginator($shown->forPage($page, self::PER_PAGE), $shown->count(), self::PER_PAGE, $page, ['path' => $request->url(), 'query' => $request->query()]),
            'counts' => $counts,
            'monthlyPence' => $rows->sum('subscriptionPence'),
            'plans' => $this->plans->all(),
            'filters' => $filters,
            'billingEnabled' => $this->plans->billingEnabled(),
        ]);
    }

    public function show(Workspace $workspace): View
    {
        return view('admin.workspaces.show', [
            ...$this->overview->for($workspace),
            'history' => $workspace->billingEvents()->with('user')->latest('id')->limit(50)->get(),
            'approvedBy' => $workspace->approved_by_id === null ? null : \App\Models\User::withTrashed()->find($workspace->approved_by_id),
        ]);
    }

    /** An agreed allowance or price for one workspace. The price has to exist in Stripe first; this only points at it. */
    public function terms(Request $request, Workspace $workspace, WorkspaceSubscriptions $subscriptions): RedirectResponse
    {
        $data = $request->validate([
            'servers' => ['nullable', 'integer', 'between:1,1000'],
            'price' => ['nullable', 'numeric', 'between:0.5,100000', 'required_with:stripe_price_id'],
            'stripe_price_id' => ['nullable', 'string', 'max:100', 'regex:/^price_[A-Za-z0-9_]+$/', 'required_with:price'],
            'reason' => ['required', 'string', 'max:255'],
        ], ['stripe_price_id.regex' => 'Paste the price’s id from Stripe. It starts with price_.']);
        $by = $this->signedInUser($request);
        $servers = isset($data['servers']) ? (int) $data['servers'] : null;
        $pence = isset($data['price']) ? (int) round((float) $data['price'] * 100) : null;
        $workspace->update([
            'approved_servers' => $servers, 'approved_price_pence' => $pence, 'approved_stripe_price_id' => $data['stripe_price_id'] ?? null,
            'approval_reason' => $data['reason'], 'approved_by_id' => $by->id,
        ]);
        $said = array_filter([$servers === null ? null : "{$servers} servers", $pence === null ? null : '£' . number_format($pence / 100, 2) . ' a month']);
        $subscriptions->record($workspace, 'terms_agreed', $said === [] ? 'Lifna removed the agreed terms' : 'Lifna agreed ' . implode(' and ', $said), $by);

        return to_route('admin.workspaces.show', $workspace)->with('success', 'Saved. An agreed price applies when they next start a plan; an agreed allowance applies now.');
    }

    public function sync(Workspace $workspace, SubscriptionGateway $gateway, WorkspaceSubscriptions $subscriptions): RedirectResponse
    {
        $subscription = $workspace->subscription();
        if (! $subscription instanceof WorkspaceSubscription || $subscription->stripe_subscription_id === null) {
            return back()->with('error', 'This workspace has no subscription in Stripe.');
        }
        try {
            $subscriptions->sync($gateway->retrieve($subscription->stripe_subscription_id));
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Stripe could not be read. Nothing has changed.');
        }

        return back()->with('success', 'Matches Stripe.');
    }
}
