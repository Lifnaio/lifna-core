<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\BillingDealResolver;
use App\Services\BillingDealService;
use App\Services\DeletionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminSiteController extends Controller
{
    public function index(Request $request, BillingDealResolver $resolver): View
    {
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $health = $request->string('health')->toString();
        $problem = fn ($query) => $query->where(fn ($inner) => $inner->where('status', 'failed')->orWhere('health_ok', false));

        $sites = Site::with(['user', 'agency'])
            ->when($search !== '', fn ($query) => $query->where(fn ($inner) => $inner
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('slug', 'like', '%' . $search . '%')
                ->orWhereHas('user', fn ($owner) => $owner->where('email', 'like', '%' . $search . '%'))))
            ->when($health === 'problem', fn ($query) => $query->whereHas('environments', $problem))
            ->when($health === 'healthy', fn ($query) => $query->whereDoesntHave('environments', $problem))
            ->with([
                'currentUsage',
                'environments' => fn ($query) => $query
                    ->select('id', 'site_id', 'name', 'slug', 'type', 'status', 'health_ok', 'health_message', 'last_health_check_at', 'last_deploy_at', 'drupal_installed_at')
                    ->latest('id'),
            ])
            ->withCount([
                'environments',
                'environments as healthy_environments_count' => fn ($query) => $query
                    ->where('status', 'active')
                    ->where('health_ok', true),
                'environments as unhealthy_environments_count' => fn ($query) => $query
                    ->where(fn ($inner) => $inner
                        ->where('status', 'failed')
                        ->orWhere('health_ok', false)),
            ])
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $period = now()->format('Y-m');
        $stats = [
            'total_sites' => Site::count(),
            'active_sites' => Site::where('status', 'active')->count(),
            'unhealthy_environments' => Environment::where(fn ($query) => $query
                ->where('status', 'failed')
                ->orWhere('health_ok', false))
                ->count(),
            'over_limit_sites' => UsageRecord::where('period', $period)
                ->where('over_limit', true)
                ->count(),
            'storage_bytes' => (int) UsageRecord::where('period', $period)
                ->sum(DB::raw('db_size_bytes + files_size_bytes')),
        ];

        return view('admin.sites.index', [
            'sites' => $sites,
            'deals' => $resolver->effectiveForMany($sites->items()),
            'stats' => $stats,
            'search' => $search,
            'health' => $health,
        ]);
    }

    public function updateBillingExemption(Request $request, Site $site, BillingDealService $deals, BillingDealResolver $resolver): RedirectResponse
    {
        $validated = $request->validate([
            'billing_exempt' => ['required', 'boolean'],
        ]);
        $admin = $request->user();
        abort_unless($admin instanceof User, 403);

        if ((bool) $validated['billing_exempt']) {
            $deals->give($site, ['kind' => 'free', 'reason' => 'Made free from the admin Sites list'], $admin);
        } else {
            $own = $deals->activeDealOn($site);
            if ($own instanceof BillingDeal) {
                $deals->end($own, $admin);
            }

            $inherited = $resolver->effectiveFor($site->refresh());
            if ($inherited?->isFree()) {
                return redirect()->back(fallback: route('admin.sites'))
                    ->with('error', "{$site->name} is free through a deal on its {$inherited->targetType()}. End or change that deal under Billing deals.");
            }

            $deals->apply([$site]);
        }

        $state = $site->refresh()->isBillingExempt() ? 'is now free' : 'is back on standard billing';

        return redirect()
            ->back(fallback: route('admin.sites'))
            ->with('success', "{$site->name} {$state}.");
    }

    public function confirmDelete(Site $site): View
    {
        $site->load(['user', 'agency', 'environments' => fn ($query) => $query->latest('id')]);
        $site->loadCount('environments');

        return view('admin.sites.confirm-delete', ['site' => $site]);
    }

    public function destroy(Request $request, Site $site, DeletionService $deletionService): RedirectResponse
    {
        $rules = [
            'confirm' => ['required', 'in:DELETE SITE'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];

        if ($site->environments()->exists()) {
            $rules['delete_environments'] = ['accepted'];
        }

        $validated = $request->validate($rules);

        $name = $site->name;
        $reason = trim('Admin deletion by ' . $request->user()->email . '. ' . ($validated['reason'] ?? ''));
        $deletionRequest = $deletionService->requestSiteDeletion($request->user(), $site, $reason, now());

        $deletionService->queueSiteDeletion($deletionRequest);

        return redirect()
            ->route('admin.sites')
            ->with('success', "Deleting {$name}. It disappears from this list once its servers have removed it.");
    }

    public function agencies(): View
    {
        $agencies = Agency::with(['owner'])
            ->withCount('sites')
            ->latest()
            ->paginate(25);

        return view('admin.agencies.index', ['agencies' => $agencies]);
    }
}
