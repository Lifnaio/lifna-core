<?php

namespace App\Http\Controllers;

use App\Jobs\ProvisionSiteJob;
use App\Models\Site;
use App\Services\BillingService;
use Illuminate\Http\Request;

class SiteController extends Controller
{
    public function __construct(private readonly BillingService $billingService) {}

    public function index(Request $request)
    {
        $sites = $request->user()->sites()
            ->with(['currentUsage', 'productionEnvironment'])
            ->latest()
            ->paginate(12);

        return view('sites.index', compact('sites'));
    }

    public function create()
    {
        return view('sites.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:63', 'unique:sites', 'regex:/^[a-z0-9\-]+$/'],
            'type' => ['required', 'in:new,github,gitlab'],
            'git_remote_url' => ['nullable', 'url', 'required_if:type,github', 'required_if:type,gitlab'],
            'git_token' => ['nullable', 'string', 'max:500'],
            'git_default_branch' => ['nullable', 'string', 'max:100'],
            'git_develop_branch' => ['nullable', 'string', 'max:100'],
            'drupal_package' => ['nullable', 'in:drupal/cms,drupal/recommended-project'],
        ]);

        $site = $request->user()->sites()->create([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'type' => $validated['type'],
            'git_remote_url' => $validated['git_remote_url'] ?? null,
            'git_provider' => $validated['type'] !== 'new' ? $validated['type'] : null,
            'git_token' => $validated['git_token'] ?? null,
            'git_default_branch' => $validated['git_default_branch'] ?? 'main',
            'git_develop_branch' => $validated['git_develop_branch'] ?? 'develop',
            'drupal_package' => $validated['type'] === 'new' ? ($validated['drupal_package'] ?? 'drupal/cms') : 'drupal/cms',
            'status' => 'provisioning',
            'billing_status' => 'free',
            'trial_ends_at' => now()->addDays(config('lifna.free_trial_days')),
        ]);

        ProvisionSiteJob::dispatch($site)->onQueue('provisioning');

        return redirect()->route('sites.show', $site->slug)
            ->with('success', 'Site is being provisioned. This usually takes 1-2 minutes.');
    }

    public function show(string $slug)
    {
        $site = $this->getSiteForUser($slug);

        $site->load([
            'environments',
            'deployments' => fn ($q) => $q->latest()->take(5),
            'backups' => fn ($q) => $q->latest()->take(3),
            'currentUsage',
            'securityUpdateRuns' => fn ($q) => $q->latest()->take(3),
        ]);

        // For the create-preview form: list remote branches from the production env
        // (best-effort; falls back to empty list if git isn't available).
        $branches = [];
        if ($site->productionEnvironment && $site->productionEnvironment->status === 'active') {
            try {
                $branches = app(\App\Services\SiteProvisioningService::class)
                    ->listBranches($site->productionEnvironment);
            } catch (\Throwable $e) {
                // Silent fallback — the form just becomes a free-text input
            }
        }

        return view('sites.show', compact('site', 'branches'));
    }

    public function addDomain(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);

        $validated = $request->validate([
            'custom_domain' => ['required', 'string', 'max:255', 'unique:sites,custom_domain,' . $site->id],
        ]);

        // Require billing before activating custom domain
        $user = $request->user();
        if (! $user->hasDefaultPaymentMethod() && ! $site->agency_id) {
            return back()->withErrors(['billing' => 'Please add a payment method before adding a custom domain.']);
        }

        $site->update(['custom_domain' => $validated['custom_domain']]);
        $this->billingService->activateBilling($site, $user);

        return back()->with('success', 'Custom domain added. Follow the DNS instructions to activate.');
    }

    public function destroy(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('delete', $site);

        $deletionService = app(\App\Services\DeletionService::class);
        $deletionRequest = $deletionService->requestSiteDeletion($request->user(), $site, $request->input('reason'));
        // Local-first behaviour: tear down containers/volumes and remove the row immediately.
        // (For GDPR-style retention, run via the scheduled `lifna:process-deletions` instead.)
        $deletionService->processSiteDeletion($deletionRequest);

        return redirect()->route('sites.index')
            ->with('success', "Site '{$site->name}' has been deleted.");
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }
}
