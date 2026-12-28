<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Agency;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageRecord;
use App\Rules\TypedName;
use App\Services\DeletionService;
use App\Services\EnvironmentMoveService;
use App\Services\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminSiteController extends Controller
{
    public function index(Request $request): View
    {
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);
        $health = $request->string('health')->toString();
        // A paused environment is switched off on purpose, so not answering is not a fault.
        $problem = fn ($query) => $query->where('status', '!=', 'paused')
            ->where(fn ($inner) => $inner->where('status', 'failed')->orWhere('health_ok', false));

        $sites = Site::with(['user', 'team', 'agency'])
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
                'environments as running_environments_count' => fn ($query) => $query->where('status', '!=', 'paused'),
                'environments as unhealthy_environments_count' => $problem,
            ])
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $period = now()->format('Y-m');
        $stats = [
            'total_sites' => Site::count(),
            'active_sites' => Site::where('status', 'active')->count(),
            'unhealthy_environments' => $problem(Environment::query())->count(),
            'over_limit_sites' => UsageRecord::where('period', $period)
                ->where('over_limit', true)
                ->count(),
            'storage_bytes' => (int) UsageRecord::where('period', $period)
                ->sum(DB::raw('db_size_bytes + files_size_bytes')),
        ];

        return view('admin.sites.index', ['sites' => $sites, 'stats' => $stats, 'search' => $search, 'health' => $health]);
    }

    /** What running the service needs. The site's own pages stay closed unless the customer allows support access. */
    public function show(Request $request, Site $site, SupportAccess $access, EnvironmentMoveService $moves): View
    {
        $site->load(['user', 'environments']);

        return view('admin.sites.show', [
            'site' => $site,
            'ownAccess' => $this->signedInUser($request)->can('viewAsMember', $site),
            'grant' => $access->activeFor($site),
            'podHosting' => $moves->hostingOverview($site),
        ]);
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
            'confirm_name' => [new TypedName($site->name)],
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
