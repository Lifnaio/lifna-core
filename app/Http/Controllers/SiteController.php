<?php

namespace App\Http\Controllers;

use App\Jobs\ProvisionSiteJob;
use App\Jobs\RefreshDrupalInstallStateJob;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\BillingService;
use App\Services\CurrentTeam;
use App\Services\DomainVerifier;
use App\Services\EnvFileParser;
use App\Services\EnvironmentMoveService;
use App\Services\EnvVariableBulkEditor;
use App\Services\EnvVariableOverview;
use App\Services\GitHubService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\PodPlacementService;
use App\Services\ResendDomainService;
use App\Services\SiteProvisioningService;
use App\Services\WorkspaceBillingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

class SiteController extends Controller
{
    public function __construct(
        private readonly BillingService $billingService,
        private readonly GitHubService $github,
        private readonly PodPlacementService $placement,
        private readonly ServerCatalogue $catalogue,
    ) {}

    public function index(Request $request, CurrentTeam $currentTeam)
    {
        $user = $this->signedInUser($request);
        $isAdmin = $user->isAdmin();

        $sites = ($isAdmin ? Site::query() : $currentTeam->sites($user))
            ->with(['currentUsage', 'environments', 'user', 'agency'])
            ->withCount(['environments', 'queuedDeployments', 'openPilotTasks'])
            ->latest()
            ->paginate(12);

        return view('sites.index', ['sites' => $sites, 'isAdmin' => $isAdmin]);
    }

    public function create(Request $request)
    {
        $isFirstSite = $request->user()->sites()->count() === 0;
        $githubRepositories = [];
        $githubError = null;

        if ($request->user()->hasGithubConnection()) {
            try {
                $githubRepositories = $this->github->repositories($request->user());
            } catch (RuntimeException $e) {
                $githubError = $e->getMessage();
            }
        }

        $dedicatedServers = Server::where('user_id', auth()->id())
            ->where('status', '!=', 'revoked')
            ->withCount('environments')
            ->orderBy('name')
            ->get();

        return view('sites.create', [
            'isFirstSite' => $isFirstSite,
            'githubRepositories' => $githubRepositories,
            'githubError' => $githubError,
            'githubInstallUrl' => $this->github->installUrl(),
            'phpVersions' => Site::phpVersionsForNewSites(),
            'starters' => Site::starters(),
            'sharedRefusals' => [
                'new' => $this->placement->newSiteRefusal('new'),
                'github' => $this->placement->newSiteRefusal('github'),
            ],
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'dedicatedServers' => $dedicatedServers,
            'githubReadyServerIds' => $dedicatedServers
                ->filter(fn (Server $server): bool => $this->placement->serverCanHost($server, 'github'))
                ->pluck('id')
                ->all(),
            'dedicatedFromPence' => $this->dedicatedFromPence(),
        ]);
    }

    /** The cheapest dedicated server a customer can order today, to show next to the shared price. */
    private function dedicatedFromPence(): ?int
    {
        if (! config('lifna.pod.enabled')) {
            return null;
        }
        $prices = collect($this->catalogue->orderForm()['options'])
            ->flatMap(fn (array $offer): array => $offer['sizes'])
            ->flatMap(fn (array $size): array => array_values($size['price_pence']));
        $cheapest = $prices->min();

        return is_int($cheapest) ? $cheapest : null;
    }

    public function store(Request $request, CurrentTeam $currentTeam)
    {
        /** @var User $user */
        $user = $request->user();
        $team = $currentTeam->for($user);
        abort_if($team && ! $team->roleOf($user)?->canChangeSites(), 403, 'Viewers cannot create sites in this team.');
        // The create form submits a single `starter` choice; `type` and
        // `drupal_package` stay accepted so API-style posts keep working.
        if (filled($request->input('starter'))) {
            $starter = $request->string('starter')->toString();
            $request->merge($starter === 'github'
                ? ['type' => 'github']
                : ['type' => 'new', 'drupal_package' => $starter]);
        }

        $validated = $request->validate([
            'starter' => ['nullable', 'string', Rule::in(['github', ...array_keys(Site::starters())])],
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:63', 'unique:sites', 'regex:/^[a-z0-9\-]+$/'],
            'type' => ['required', 'in:new,github'],
            'github_repository' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/'],
            'git_default_branch' => ['nullable', 'string', 'max:100'],
            'git_develop_branch' => ['nullable', 'string', 'max:100'],
            'drupal_package' => ['nullable', Rule::in(array_keys(Site::starters()))],
            'php_version' => ['nullable', Rule::in(Site::phpVersionsForNewSites())],
            'hosting' => ['nullable', Rule::in(['shared', 'dedicated'])],
            'server_id' => ['nullable', 'required_if:hosting,dedicated', 'integer'],
        ]);

        $dedicated = null;
        if (($validated['hosting'] ?? 'shared') === 'dedicated') {
            $dedicated = config('lifna.pod.enabled')
                ? Server::whereKey($validated['server_id'])->where('user_id', $user->id)->where('status', '!=', 'revoked')->first()
                : null;
            if (! $dedicated instanceof Server) {
                return back()->withInput()->withErrors(['server_id' => 'Choose one of your servers.']);
            }
        }

        $refusal = $this->placement->newSiteRefusal($validated['type'], $dedicated);
        if ($refusal !== null) {
            return back()->withInput()->withErrors([$dedicated instanceof Server ? 'server_id' : 'hosting' => $refusal]);
        }

        $gitRemoteUrl = null;
        $gitToken = null;
        $githubInstallationId = null;
        $gitDefaultBranch = ($validated['git_default_branch'] ?? null) ?: 'main';

        if ($validated['type'] === 'github') {
            if (! $user->hasGithubConnection()) {
                return back()->withInput()->withErrors([
                    'github_repository' => 'Connect GitHub before choosing a repository.',
                ]);
            }

            if (blank($validated['github_repository'] ?? null)) {
                return back()->withInput()->withErrors([
                    'github_repository' => 'Choose a GitHub repository.',
                ]);
            }

            try {
                $repository = $this->github->repository($user, $validated['github_repository']);
            } catch (RuntimeException $e) {
                return back()->withInput()->withErrors([
                    'github_repository' => $e->getMessage(),
                ]);
            }

            $gitRemoteUrl = $repository['clone_url'];
            $gitToken = $this->github->userToken($user);

            if ($this->github->usesGitHubApp()) {
                try {
                    $githubInstallationId = $this->github->installationIdForRepository($repository['full_name']);
                } catch (RuntimeException $e) {
                    return back()->withInput()->withErrors(['github_repository' => $e->getMessage()]);
                }

                if ($githubInstallationId === null) {
                    return back()->withInput()->withErrors([
                        'github_repository' => 'Install the Lifna GitHub App on this repository first, then choose it again.',
                    ]);
                }

                // With the App, the site gets per-repository tokens on demand, so
                // no copy of the customer's account token is stored on the site.
                $gitToken = null;
            }
            $gitDefaultBranch = ($validated['git_default_branch'] ?? null) ?: $repository['default_branch'];

            try {
                $this->github->ensurePushWebhook($user, $repository['full_name']);
            } catch (RuntimeException $e) {
                Log::warning('Could not configure GitHub push webhook during site import', [
                    'repository' => $repository['full_name'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $site = $user->sites()->create([
            'team_id' => $team?->id,
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'type' => $validated['type'],
            'hosting' => $dedicated instanceof Server ? 'dedicated' : 'shared',
            'server_id' => $dedicated?->id,
            'git_remote_url' => $gitRemoteUrl,
            'git_provider' => $validated['type'] !== 'new' ? $validated['type'] : null,
            'git_token' => $gitToken,
            'github_installation_id' => $githubInstallationId,
            'git_default_branch' => $gitDefaultBranch,
            'git_develop_branch' => ($validated['git_develop_branch'] ?? null) ?: 'develop',
            'drupal_package' => $validated['type'] === 'new' ? ($validated['drupal_package'] ?? 'drupal/cms') : 'drupal/cms',
            'php_version' => $validated['php_version'] ?? config('lifna.default_php_version'),
            'db_driver' => $this->placement->databaseDriverForNewSites($validated['type'], $dedicated),
            'status' => 'provisioning',
            'billing_status' => 'free',
            'trial_ends_at' => now()->addDays(config('lifna.free_trial_days')),
        ]);

        // Open a pending Action up-front so the site page shows progress immediately,
        // before the queue worker picks up ProvisionSiteJob.
        $action = app(\App\Services\ActionRecorder::class)
            ->start('provision', $site, null, $user, "Provisioning site {$site->name}");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued.']);

        ProvisionSiteJob::dispatch($site, $action->id)->onQueue('provisioning');

        return redirect()->route('sites.show', $site->slug)
            ->with('success', 'Site is being provisioned. This usually takes 1-2 minutes.');
    }

    public function show(string $slug, EnvironmentMoveService $moves)
    {
        $site = $this->getSiteForUser($slug);

        $site->load([
            'domains',
            'primaryDomain',
            'environments',
            'deployments' => fn ($q) => $q->latest()->take(5),
            'backups' => fn ($q) => $q->latest()->take(3),
            'currentUsage',
            'pilotTasks' => fn ($q) => $q->with('finding')->latest()->take(3),
        ]);

        $this->refreshInstallStateIfStale($site);

        $branches = [];
        if ($site->git_provider === 'github') {
            $githubWebhookCheckedAt = $site->github_webhook_checked_at;
            if (! $githubWebhookCheckedAt instanceof \Illuminate\Support\Carbon || $githubWebhookCheckedAt->lt(now()->subDay())) {
                try {
                    $this->github->ensurePushWebhookForSite($site);
                } catch (\Throwable $e) {
                    Log::warning('Could not configure GitHub push webhook for existing site', [
                        'site_id' => $site->id,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    $site->forceFill(['github_webhook_checked_at' => now()])->save();
                }
            }

            try {
                $branches = $this->github->branches($site);
            } catch (\Throwable) {
                $branches = [];
            }
        }

        $productionEnvironment = $site->productionEnvironment;
        if (! $productionEnvironment instanceof Environment) {
            $productionEnvironment = null;
        }

        if ($branches === [] && $productionEnvironment instanceof Environment && $productionEnvironment->status === 'active') {
            try {
                $branches = app(SiteProvisioningService::class)
                    ->listBranches($productionEnvironment);
            } catch (\Throwable) {
                $branches = [];
            }
        }

        $this->allowCardCheckoutRedirect($site);

        $user = $this->signedInUser(request());

        return view('sites.show', [
            'site' => $site,
            'branches' => $branches,
            'needsCardToActivate' => $this->billingService->needsCardToActivate($site, $user),
            'podHosting' => $user->isAdmin() ? $moves->hostingOverview($site) : null,
        ]);
    }

    public function settings(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $site->load(['domains', 'primaryDomain', 'integrations', 'environments']);
        $this->allowCardCheckoutRedirect($site);

        return view('sites.settings', [
            'site' => $site,
            'phpVersions' => $site->phpVersionChoices(),
            'needsCardToActivate' => $this->billingService->needsCardToActivate($site, $this->signedInUser(request())),
        ]);
    }

    public function updateName(Request $request, string $slug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'site_name' => ['required', 'string', 'max:80'],
        ]);

        $site->update([
            'name' => $validated['site_name'],
        ]);

        return back()->with('success', 'Site name saved.');
    }

    public function updatePreviewSettings(Request $request, string $slug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'preview_auto_stop_minutes' => ['required', 'integer', Rule::in(array_keys(Site::PREVIEW_AUTO_STOP_OPTIONS))],
        ]);

        $site->update(['preview_auto_stop_minutes' => (int) $validated['preview_auto_stop_minutes']]);

        return back()->with('success', 'Previews now ' . ($site->preview_auto_stop_minutes > 0 ? 'stop after ' . $site->previewAutoStopLabel() . '.' : 'keep running until you stop or remove them.'));
    }

    public function addDomain(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'custom_domain' => [
                'required',
                'string',
                'max:253',
                'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i',
                Rule::unique('site_domains', 'domain'),
                Rule::unique('sites', 'custom_domain')->ignore($site->id),
            ],
        ]);

        // Require billing before activating custom domain
        $user = $request->user();
        if (! $site->isBillingExempt() && ! $user->hasDefaultPaymentMethod() && ! $site->agency_id) {
            return back()->withErrors(['billing' => 'Please add a payment method before adding a custom domain.']);
        }

        $domainName = strtolower((string) $validated['custom_domain']);
        $domain = $site->domains()->create([
            'domain' => $domainName,
            'is_primary' => ! $site->domains()->exists(),
            'verified' => false,
            'domain_status' => 'pending',
            'ssl_status' => 'none',
            'check_error' => null,
        ]);
        if (! $domain instanceof SiteDomain) {
            abort(500);
        }

        $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));
        $this->billingService->activateBilling($site, $user);

        app(DomainVerifier::class)->verifySiteDomain($domain);
        app(ResendDomainService::class)->ensureDomain($domain);
        $domain->refresh();
        if ($domain->is_primary) {
            $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));
        }
        if ($domain->verified) {
            $this->finalizeVerifiedDomain($this->refreshSiteWithPrimary($site), $domain);
        }

        // Audit
        app(\App\Services\ActionRecorder::class)
            ->start('audit', $site, null, $user, "Custom domain added {$domainName}")
            ->succeed('Done.');

        return back()->with('success', 'Custom domain added. Follow the DNS instructions to activate.');
    }

    public function verifyDomain(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        if (! $site->custom_domain) {
            return back()->with('error', 'No custom domain configured.');
        }
        app(DomainVerifier::class)->verify($site);
        $site = $site->fresh();
        if ($site->custom_domain_verified) {
            $this->finalizeVerifiedDomain($site);
        }

        return back()->with('success', "DNS check complete: {$site->domain_status}.");
    }

    public function verifySiteDomain(string $slug, SiteDomain $domain): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        $result = app(DomainVerifier::class)->verifySiteDomain($domain);
        $domain->refresh();
        if ($domain->is_primary) {
            $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));
        }
        if ($domain->verified) {
            $this->finalizeVerifiedDomain($this->refreshSiteWithPrimary($site), $domain);
        }

        return back()->with('success', "DNS check complete for {$domain->domain}: {$result['status']}.");
    }

    public function setupRelayDomain(string $slug, SiteDomain $domain, ResendDomainService $resend): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        $resend->ensureDomain($domain);
        $domain->refresh();
        if ($domain->resend_check_error) {
            return back()->with('error', "Lifna relay DNS setup failed for {$domain->domain}: {$domain->resend_check_error}");
        }

        return back()->with('success', "Lifna relay DNS records are ready for {$domain->domain}.");
    }

    public function verifyRelayDomain(string $slug, SiteDomain $domain, ResendDomainService $resend): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        $previouslyVerified = $domain->resendDomainVerified();
        $resend->verifyDomain($domain);
        $domain->refresh();

        if ($domain->resend_check_error) {
            return back()->with('error', "Lifna relay DNS verification failed for {$domain->domain}: {$domain->resend_check_error}");
        }

        if (! $previouslyVerified && $domain->resendDomainVerified() && $site->relaySenderSiteDomain($site->relay_from_address)?->is($domain)) {
            $this->restartAllEnvs($site, 'email relay domain verification');
        }

        return back()->with('success', "Lifna relay DNS check complete for {$domain->domain}: {$domain->resend_domain_status}.");
    }

    public function setPrimaryDomain(string $slug, SiteDomain $domain): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        if (! $domain->verified) {
            return back()->withErrors(['custom_domain' => 'Verify this domain before making it the default.']);
        }

        $site->domains()->update(['is_primary' => false]);
        $domain->update(['is_primary' => true]);
        $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));

        app(\App\Services\TraefikRouter::class)->regenerate();
        if ($site->hasBunnyCdn()) {
            try {
                $bunny = app(\App\Services\BunnyCdnService::class);
                $bunny->activateCustomHostnameFor($site, $domain->domain);
                $bunny->syncCanonicalRedirects($this->refreshSiteWithPrimary($site));
            } catch (\Throwable $e) {
                $site->update(['bunny_last_error' => $e->getMessage()]);
            }
        }
        $productionEnvironment = $this->refreshProductionRuntimeConfig($this->refreshSiteWithPrimary($site));
        if ($productionEnvironment instanceof Environment) {
            \App\Jobs\EnsureTenantCertificatesJob::dispatch($productionEnvironment->id)->onQueue('default');
        }

        return back()->with('success', "{$domain->domain} is now the default domain.");
    }

    public function removeSiteDomain(string $slug, SiteDomain $domain): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        $wasPrimary = $domain->is_primary;
        $label = $domain->domain;
        $domain->delete();

        if ($wasPrimary) {
            $replacement = $site->domains()->where('verified', true)->orderBy('domain')->first()
                ?? $site->domains()->orderBy('domain')->first();
            if ($replacement instanceof SiteDomain) {
                $replacement->update(['is_primary' => true]);
            }
        }

        $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));
        app(\App\Services\TraefikRouter::class)->regenerate();

        return back()->with('success', "Removed {$label}.");
    }

    private function finalizeVerifiedDomain(Site $site, ?SiteDomain $domain = null): void
    {
        if (! $site->domains()->where('verified', true)->exists() && ! $site->custom_domain_verified) {
            return;
        }

        if ($site->hasBunnyCdn()) {
            try {
                $bunny = app(\App\Services\BunnyCdnService::class);
                $hostname = $domain?->domain ?: $site->custom_domain;
                if ($hostname) {
                    $bunny->activateCustomHostnameFor($site, $hostname);
                }
                $bunny->syncCanonicalRedirects($this->refreshSiteWithPrimary($site));
            } catch (\Throwable $e) {
                $site->update(['bunny_last_error' => $e->getMessage()]);
            }

            app(\App\Services\TraefikRouter::class)->regenerate();
            $this->refreshProductionRuntimeConfig($this->refreshSiteWithPrimary($site));

            return;
        }

        app(\App\Services\TraefikRouter::class)->regenerate();
        $productionEnvironment = $this->refreshProductionRuntimeConfig($this->refreshSiteWithPrimary($site));
        if ($productionEnvironment instanceof Environment) {
            \App\Jobs\EnsureTenantCertificatesJob::dispatch($productionEnvironment->id)->onQueue('default');
        }
    }

    private function refreshProductionRuntimeConfig(Site $site): ?Environment
    {
        $productionEnvironment = $site->relationLoaded('productionEnvironment')
            ? $site->productionEnvironment
            : $site->productionEnvironment()->first();

        if (! $productionEnvironment instanceof Environment || blank($productionEnvironment->server_path)) {
            return $productionEnvironment instanceof Environment ? $productionEnvironment : null;
        }

        $freshEnvironment = $productionEnvironment->fresh(['site.domains']);
        if ($freshEnvironment instanceof Environment) {
            $productionEnvironment = $freshEnvironment;
        }

        try {
            $result = app(SiteProvisioningService::class)->prepareRuntimeConfig($productionEnvironment);
            if (! ($result['success'] ?? false)) {
                Log::warning('Failed to refresh production runtime config after domain change', [
                    'site' => $site->slug,
                    'environment' => $productionEnvironment->slug,
                    'output' => $result['output'] ?? '',
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to refresh production runtime config after domain change', [
                'site' => $site->slug,
                'environment' => $productionEnvironment->slug,
                'error' => $e->getMessage(),
            ]);
        }

        return $productionEnvironment;
    }

    private function ensureDomainBelongsToSite(Site $site, SiteDomain $domain): void
    {
        abort_unless($domain->site_id === $site->id, 404);
    }

    private function syncPrimaryDomainMirror(Site $site): void
    {
        /** @var SiteDomain|null $primary */
        $primary = $site->primaryDomain;

        $site->forceFill([
            'custom_domain' => $primary?->domain,
            'custom_domain_verified' => (bool) $primary?->verified,
            'domain_status' => $primary ? $primary->domain_status : 'none',
            'ssl_status' => $primary ? $primary->ssl_status : 'none',
            'domain_last_checked_at' => $primary?->last_checked_at,
            'domain_check_error' => $primary?->check_error,
        ])->save();
    }

    private function refreshSiteWithPrimary(Site $site): Site
    {
        $site->refresh();
        $site->load('primaryDomain');

        return $site;
    }

    public function destroy(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('delete', $site);

        $deletionService = app(\App\Services\DeletionService::class);
        $deletionRequest = $deletionService->requestSiteDeletion($request->user(), $site, $request->input('reason'));
        $deletionService->queueSiteDeletion($deletionRequest);

        return redirect()->route('sites.index')
            ->with('success', "Site '{$site->name}' is being deleted. It disappears from this list once its servers have removed it.");
    }

    public function activateBilling(Request $request, string $slug, WorkspaceBillingService $billing): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        if (! $site->isFree()) {
            return back()->with('success', 'Your plan is already active.');
        }

        $user = $this->signedInUser($request);
        if ($this->billingService->needsCardToActivate($site, $user)) {
            if (blank(config('cashier.secret'))) {
                return back()->withErrors(['billing' => 'Please add a payment method before activating a plan.']);
            }

            try {
                return redirect()->away($billing->cardSetupUrl(
                    $user,
                    route('sites.billing.card-added', $site->slug),
                    route('sites.show', $site->slug),
                ));
            } catch (\Throwable $e) {
                report($e);

                return back()->withErrors(['billing' => 'We could not open the card form just now. Please try again in a minute.']);
            }
        }

        return $this->startLivePlan($site, $user);
    }

    public function billingCardAdded(Request $request, string $slug, WorkspaceBillingService $billing): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $user = $this->signedInUser($request);
        $sessionId = $request->query('session_id');

        if ($site->isFree() && is_string($sessionId) && $sessionId !== '') {
            try {
                $saved = $billing->saveCardFromCheckout($user, $sessionId);
            } catch (\Throwable $e) {
                report($e);
                $saved = false;
            }

            if (! $saved) {
                return redirect()->route('sites.show', $site->slug)
                    ->withErrors(['billing' => 'We could not save your card. Please try activating the plan again.']);
            }
        }

        if (! $site->isFree()) {
            return redirect()->route('sites.show', $site->slug)->with('success', 'Your plan is already active.');
        }

        return $this->startLivePlan($site, $user);
    }

    private function allowCardCheckoutRedirect(Site $site): void
    {
        // The plan modal posts to us and we redirect to Stripe Checkout; form-action covers that
        // redirect, and without this the browser drops it silently.
        if ($site->isFree()) {
            request()->attributes->set('csp_form_action', WorkspaceBillingService::CHECKOUT_ORIGIN);
        }
    }

    private function startLivePlan(Site $site, User $user): RedirectResponse
    {
        try {
            $this->billingService->activateBilling($site, $user);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('sites.show', $site->slug)
                ->withErrors(['billing' => 'We could not start your plan with our payment provider. Please check your card and try again.']);
        }

        return redirect()->route('sites.show', $site->slug)
            ->with('success', 'Plan activated — MariaDB and other paid features are now unlocked.');
    }

    public function setAddons(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $request->validate([
            'redis_enabled' => ['boolean'],
            'meilisearch_enabled' => ['boolean'],
        ]);

        $meilisearch = $request->boolean('meilisearch_enabled');
        if ($meilisearch && ! $site->meilisearch_enabled && $site->isFree()) {
            return back()->withErrors(['meilisearch_enabled' => 'Meilisearch is a paid add-on. Activate a plan to turn it on.']);
        }

        $site->update([
            'redis_enabled' => $request->boolean('redis_enabled'),
            'meilisearch_enabled' => $meilisearch,
        ]);
        $billingSynced = ! $site->wasChanged('meilisearch_enabled') || app(\App\Services\SiteAddonService::class)->syncMeilisearch($site);
        $this->restartAllEnvs($site, 'addon toggle');

        return back()->with('success', 'Add-ons updated and env containers restarted to apply.' . ($billingSynced ? '' : ' Stripe billing sync is pending.'));
    }

    public function setRuntime(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'php_version' => ['required', Rule::in($site->phpVersionChoices())],
            'confirm_runtime_change' => ['accepted'],
            'confirm_site_slug' => ['required', Rule::in([$site->slug])],
        ]);

        $site->update([
            'php_version' => $validated['php_version'],
        ]);

        $provisioner = app(SiteProvisioningService::class);
        $recorder = app(\App\Services\ActionRecorder::class);

        foreach ($site->environments()->get() as $env) {
            if (! $env instanceof Environment) {
                continue;
            }

            $env->update([
                'php_version' => $validated['php_version'],
            ]);

            if (blank($env->server_path)) {
                continue;
            }

            $action = $recorder->start('restart', $site, $env, $request->user(), "Restart {$env->name} with site runtime");
            try {
                $env->refresh();
                $ok = $provisioner->createEnvironment($site, $env);
                $env->refresh();
                if (! $ok) {
                    $action->fail($env->health_message ?: 'Container restart failed after runtime change.');

                    continue;
                }

                $env->update(['status' => 'active', 'health_message' => null]);
                $action->succeed("Restarted {$env->name} with PHP {$validated['php_version']}.");
            } catch (\Throwable $e) {
                $action->fail("Runtime restart failed: {$e->getMessage()}");
            }
        }

        if (! $site->environments()->where('status', 'failed')->exists()) {
            $site->update(['status' => 'active']);
        }

        return back()->with('success', 'Site runtime saved and provisioned environments restarted where possible.');
    }

    public function storeBuildCommand(Request $request, string $slug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $this->validateBuildCommand($request);
        $maxOrder = $site->buildCommands()->max('order');

        $site->buildCommands()->create([
            'name' => $validated['name'],
            'command' => $validated['command'],
            'order' => $validated['order'] ?? ((is_numeric($maxOrder) ? (int) $maxOrder : 0) + 10),
            'enabled' => $request->boolean('enabled', true),
            'environments' => $validated['environments'],
        ]);

        return back()->with('success', 'Build command added. It will run on matching deploys.');
    }

    public function updateBuildCommand(Request $request, string $slug, int $command): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $buildCommand = $site->buildCommands()->whereKey($command)->firstOrFail();

        $validated = $this->validateBuildCommand($request);

        $buildCommand->update([
            'name' => $validated['name'],
            'command' => $validated['command'],
            'order' => $validated['order'] ?? 0,
            'enabled' => $request->boolean('enabled'),
            'environments' => $validated['environments'],
        ]);

        return back()->with('success', 'Build command saved.');
    }

    public function destroyBuildCommand(string $slug, int $command): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $site->buildCommands()->whereKey($command)->firstOrFail()->delete();

        return back()->with('success', 'Build command removed.');
    }

    /**
     * @return array{name: string, command: string, order?: int, environments: array<int, string>}
     */
    private function validateBuildCommand(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'command' => ['required', 'string', 'max:1000'],
            'order' => ['nullable', 'integer', 'min:0', 'max:999'],
            'enabled' => ['nullable', 'boolean'],
            'environments' => ['required', 'array', 'min:1'],
            'environments.*' => ['string', 'in:production,development,preview'],
        ]);
    }

    public function emailSettings(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return redirect()->route('sites.settings', $site->slug);
    }

    public function setEmailSettings(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'mode' => ['required', 'in:platform,custom'],
            'email_sending_enabled' => ['boolean'],
            'smtp_host' => [Rule::requiredIf(fn (): bool => $request->boolean('email_sending_enabled') && $request->input('mode') === 'custom'), 'nullable', 'string', 'max:253'],
            'smtp_port' => [Rule::requiredIf(fn (): bool => $request->boolean('email_sending_enabled') && $request->input('mode') === 'custom'), 'nullable', 'integer', 'min:1', 'max:65535'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:1024'],
            'smtp_encryption' => ['nullable', 'in:tls,ssl,none'],
            'relay_from_address' => ['nullable', 'email'],
            'relay_from_name' => ['nullable', 'string', 'max:120'],
            'smtp_from_address' => ['nullable', 'email'],
            'smtp_from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $relayFromAddress = $validated['relay_from_address'] ?? null;
        if (($validated['mode'] === 'platform') && filled($relayFromAddress) && ! $site->relaySenderDomainIsVerified($relayFromAddress)) {
            return back()->withInput()->withErrors([
                'relay_from_address' => 'Use an address on a verified domain for this site, or leave it blank to use the default Lifna sender.',
            ]);
        }

        $update = [
            'email_sending_enabled' => $request->boolean('email_sending_enabled'),
            'email_use_platform_relay' => $validated['mode'] === 'platform',
            'relay_from_address' => $validated['mode'] === 'platform' ? $relayFromAddress : null,
            'relay_from_name' => $validated['mode'] === 'platform' ? ($validated['relay_from_name'] ?? null) : null,
            'smtp_host' => $validated['smtp_host'] ?? null,
            'smtp_port' => $validated['smtp_port'] ?? null,
            'smtp_username' => $validated['smtp_username'] ?? null,
            'smtp_encryption' => ($validated['smtp_encryption'] ?? null) === 'none' ? null : ($validated['smtp_encryption'] ?? null),
            'smtp_from_address' => $validated['smtp_from_address'] ?? null,
            'smtp_from_name' => $validated['smtp_from_name'] ?? null,
        ];
        // Only update password if a new one was provided — empty input keeps the old one.
        if (! empty($validated['smtp_password'])) {
            $update['smtp_password'] = $validated['smtp_password'];
        }

        $site->update($update);
        $relayDomain = null;
        if (($validated['mode'] === 'platform') && filled($relayFromAddress)) {
            $site->refresh();
            $site->load('domains');
            $relayDomain = $site->relaySenderSiteDomain($relayFromAddress);
            if ($relayDomain instanceof SiteDomain) {
                app(ResendDomainService::class)->ensureDomain($relayDomain);
                $relayDomain->refresh();
            }
        }
        $this->restartAllEnvs($site, 'email config change');

        if ($relayDomain instanceof SiteDomain && ! $relayDomain->resendDomainVerified()) {
            return back()
                ->with('success', 'Email settings saved and env containers restarted to apply.')
                ->with('warning', "Add and verify the Lifna relay DNS records for {$relayDomain->domain} before {$relayFromAddress} becomes the active sender.");
        }

        return back()->with('success', 'Email settings saved and env containers restarted to apply.');
    }

    public function setAccessSettings(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'hide_from_search_engines' => ['boolean'],
            'access_allowed_ips' => ['nullable', 'string', 'max:4000'],
        ]);

        [$allowedIps, $invalid] = $this->parseIpAllowlist($validated['access_allowed_ips'] ?? '');
        if ($invalid !== []) {
            return back()->withInput()->withErrors([
                'access_allowed_ips' => 'Invalid IP or CIDR range: ' . implode(', ', array_slice($invalid, 0, 5)),
            ]);
        }

        $site->update([
            'hide_from_search_engines' => $request->boolean('hide_from_search_engines'),
            'access_allowed_ips' => $allowedIps ?: null,
        ]);

        $this->restartAllEnvs($site, 'site access settings change');

        return back()->with('success', 'Site access settings saved and env containers restarted to apply.');
    }

    private function parseIpAllowlist(string $value): array
    {
        $entries = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $allowed = [];
        $invalid = [];

        foreach ($entries as $entry) {
            $entry = trim($entry);
            if ($this->isValidIpOrCidr($entry)) {
                $allowed[] = $entry;
            } else {
                $invalid[] = $entry;
            }
        }

        return [array_values(array_unique($allowed)), array_values(array_unique($invalid))];
    }

    private function isValidIpOrCidr(string $entry): bool
    {
        [$ip, $prefix] = array_pad(explode('/', $entry, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        if ($prefix === null) {
            return true;
        }

        if ($prefix === '' || ! ctype_digit($prefix)) {
            return false;
        }

        $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : 128;

        return (int) $prefix >= 0 && (int) $prefix <= $max;
    }

    /**
     * Recreate every active container for this site so it picks up changes that
     * are baked into the container at boot (sidecars, lifna.settings.php, env vars).
     * Provisioning is idempotent — see EnvironmentService::createProductionEnvironment.
     */
    private function restartAllEnvs(Site $site, string $reason): void
    {
        app(\App\Services\EnvironmentService::class)->restartAll($site, $reason, request()->user());
    }

    public function envVars(Request $request, string $slug, EnvVariableOverview $overview)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $rows = $overview->projectRows($site);
        $editKey = $request->string('edit')->toString();

        return view('env-vars.index', [
            'site' => $site,
            'env' => null,
            'scopes' => $overview->scopes($site),
            'ownRows' => $rows,
            'inheritedRows' => [],
            'editKey' => in_array($editKey, array_column($rows, 'key'), true) ? $editKey : null,
            'editIsOverride' => false,
            'formAction' => route('sites.set-env-var', $site->slug),
            'editUrl' => fn (string $key): string => route('sites.env-vars', ['slug' => $site->slug, 'edit' => $key]),
            'deleteUrl' => fn (string $key): string => route('sites.delete-env-var', [$site->slug, $key]),
        ]);
    }

    public function setEnvVar(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[A-Z][A-Z0-9_]*$/'],
            'value' => ['required', 'string', 'max:8192'],
        ], [
            'key.regex' => 'Variable name must be UPPER_SNAKE_CASE (e.g. STRIPE_SECRET_KEY).',
        ]);

        $vars = $site->getEnvVarsDecrypted();
        $existing = array_key_exists($validated['key'], $vars);
        $vars[$validated['key']] = $validated['value'];
        $site->env_vars = $vars;
        $site->save();

        $verb = $existing ? 'Updated' : 'Added';

        return back()->with('success', "{$verb} project variable {$validated['key']}. Environments will pick it up on next container restart.");
    }

    public function exportEnvVars(string $slug, EnvFileParser $parser): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return response()->json(['text' => $parser->serialize($site->getEnvVarsDecrypted())]);
    }

    public function previewBulkEnvVars(Request $request, string $slug, EnvVariableBulkEditor $editor): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'env_text' => ['nullable', 'string', 'max:200000'],
            'replace' => ['nullable', 'boolean'],
        ]);

        $plan = $editor->plan($validated['env_text'] ?? '', $site->getEnvVarsDecrypted(), (bool) ($validated['replace'] ?? false));
        unset($plan['result']);

        return response()->json($plan + ['change_count' => $editor->changeCount($plan)]);
    }

    public function bulkEnvVars(Request $request, string $slug, EnvVariableBulkEditor $editor): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        // Built by hand rather than $request->validate() so a failure never flashes pasted secrets into the session.
        $validator = validator($request->only('env_text', 'replace'), [
            'env_text' => ['required_without:replace', 'nullable', 'string', 'max:200000'],
            'replace' => ['nullable', 'boolean'],
        ], ['env_text.required_without' => 'Paste at least one KEY=value line.']);
        if ($validator->fails()) {
            return back()->withErrors($validator, 'bulk');
        }

        $plan = $editor->plan($request->string('env_text')->toString(), $site->getEnvVarsDecrypted(), $request->boolean('replace'));

        if ($plan['errors'] !== []) {
            return back()->withErrors(array_map(fn (array $e): string => "Line {$e['line']}: {$e['message']}", $plan['errors']), 'bulk');
        }
        if ($editor->changeCount($plan) === 0) {
            return back()->with('success', 'Nothing to change. Every pasted value matches what is already set.');
        }

        $site->setEnvVarsAttribute($plan['result'] ?: null);
        $site->save();

        return back()->with('success', 'Saved ' . $editor->summary($plan) . ' on the project. Environments pick them up on their next restart.');
    }

    public function revealEnvVar(string $slug, string $key)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $vars = $site->getEnvVarsDecrypted();
        if (! array_key_exists($key, $vars)) {
            abort(404);
        }

        return response()->json(['key' => $key, 'value' => $vars[$key]]);
    }

    public function deleteEnvVar(string $slug, string $key)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $vars = $site->getEnvVarsDecrypted();
        unset($vars[$key]);
        $site->env_vars = $vars ?: null;
        $site->save();

        return back()->with('success', "Removed project variable {$key}.");
    }

    private function getSiteForUser(string $slug): Site
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return $site;
    }

    // The installer panel waits on drupal_installed_at; a check from here means it clears without waiting on the scheduler.
    private function refreshInstallStateIfStale(Site $site): void
    {
        $prod = $site->environments->firstWhere('type', 'production');
        if (! $prod instanceof Environment || $prod->status !== 'active' || $prod->drupal_installed_at !== null) {
            return;
        }
        if ($prod->server_id === null && blank($prod->server_path)) {
            return;
        }
        $checkedAt = $prod->last_health_check_at;
        if ($checkedAt instanceof \Illuminate\Support\Carbon && $checkedAt->gt(now()->subMinutes(5))) {
            return;
        }

        RefreshDrupalInstallStateJob::dispatch($prod);
    }
}
