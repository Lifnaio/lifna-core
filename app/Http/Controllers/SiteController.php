<?php

namespace App\Http\Controllers;

use App\Jobs\ProvisionSiteJob;
use App\Models\Site;
use App\Services\BillingService;
use App\Services\GitHubService;
use Illuminate\Http\Request;
use RuntimeException;

class SiteController extends Controller
{
    public function __construct(
        private readonly BillingService $billingService,
        private readonly GitHubService $github,
    ) {}

    public function index(Request $request)
    {
        $sites = $request->user()->sites()
            ->with(['currentUsage', 'environments'])
            ->withCount('environments')
            ->latest()
            ->paginate(12);

        return view('sites.index', compact('sites'));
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

        return view('sites.create', compact('isFirstSite', 'githubRepositories', 'githubError'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:63', 'unique:sites', 'regex:/^[a-z0-9\-]+$/'],
            'type' => ['required', 'in:new,github'],
            'github_repository' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/'],
            'git_default_branch' => ['nullable', 'string', 'max:100'],
            'git_develop_branch' => ['nullable', 'string', 'max:100'],
            'drupal_package' => ['nullable', 'in:drupal/cms,drupal/recommended-project'],
        ]);

        $gitRemoteUrl = null;
        $gitToken = null;
        $gitDefaultBranch = ($validated['git_default_branch'] ?? null) ?: 'main';

        if ($validated['type'] === 'github') {
            if (! $request->user()->hasGithubConnection()) {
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
                $repository = $this->github->repository($request->user(), $validated['github_repository']);
            } catch (RuntimeException $e) {
                return back()->withInput()->withErrors([
                    'github_repository' => $e->getMessage(),
                ]);
            }

            $gitRemoteUrl = $repository['clone_url'];
            $gitToken = $request->user()->getGithubTokenDecrypted();
            $gitDefaultBranch = ($validated['git_default_branch'] ?? null) ?: $repository['default_branch'];
        }

        $site = $request->user()->sites()->create([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'type' => $validated['type'],
            'git_remote_url' => $gitRemoteUrl,
            'git_provider' => $validated['type'] !== 'new' ? $validated['type'] : null,
            'git_token' => $gitToken,
            'git_default_branch' => $gitDefaultBranch,
            'git_develop_branch' => ($validated['git_develop_branch'] ?? null) ?: 'develop',
            'drupal_package' => $validated['type'] === 'new' ? ($validated['drupal_package'] ?? 'drupal/cms') : 'drupal/cms',
            'status' => 'provisioning',
            'billing_status' => 'free',
            'trial_ends_at' => now()->addDays(config('lifna.free_trial_days')),
        ]);

        // Open a pending Action up-front so the site page shows progress immediately,
        // before the queue worker picks up ProvisionSiteJob.
        $action = app(\App\Services\ActionRecorder::class)
            ->start('provision', $site, null, $request->user(), "Provisioning site {$site->name}");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued.']);

        ProvisionSiteJob::dispatch($site, $action->id)->onQueue('provisioning');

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
        $this->authorize('update', $site);

        $validated = $request->validate([
            'custom_domain' => ['required', 'string', 'max:255', 'unique:sites,custom_domain,' . $site->id],
        ]);

        // Require billing before activating custom domain
        $user = $request->user();
        if (! $user->hasDefaultPaymentMethod() && ! $site->agency_id) {
            return back()->withErrors(['billing' => 'Please add a payment method before adding a custom domain.']);
        }

        $previous = $site->custom_domain;
        $site->update([
            'custom_domain' => $validated['custom_domain'],
            'domain_status' => 'pending',
            'ssl_status' => 'none',
            'domain_check_error' => null,
        ]);
        $this->billingService->activateBilling($site, $user);

        app(\App\Services\DomainVerifier::class)->verify($site);
        if ($site->fresh()->custom_domain_verified) {
            app(\App\Services\TraefikRouter::class)->regenerate();
            if ($site->productionEnvironment) {
                \App\Jobs\EnsureTenantCertificatesJob::dispatch($site->productionEnvironment->id)->onQueue('default');
            }
        }

        // Audit
        app(\App\Services\ActionRecorder::class)
            ->start('audit', $site, null, $user, 'Custom domain ' . ($previous ? "changed from {$previous} to" : 'set to') . " {$validated['custom_domain']}")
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
        app(\App\Services\DomainVerifier::class)->verify($site);
        if ($site->fresh()->custom_domain_verified) {
            app(\App\Services\TraefikRouter::class)->regenerate();
            if ($site->productionEnvironment) {
                \App\Jobs\EnsureTenantCertificatesJob::dispatch($site->productionEnvironment->id)->onQueue('default');
            }
        }

        return back()->with('success', "DNS check complete: {$site->fresh()->domain_status}.");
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

    public function promoteDatabase(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        if ($site->usesMariadb()) {
            return back()->withErrors(['error' => 'This site is already on MariaDB.']);
        }

        $action = app(\App\Services\ActionRecorder::class)->start(
            'promote_db', $site, null, $request->user(),
            "Promote {$site->name} from SQLite to MariaDB",
        );
        \App\Jobs\PromoteDatabaseJob::dispatch($site, $action->id)->onQueue('provisioning');

        return back()->with('success', 'Database promotion queued — your envs stay on SQLite until the migration completes successfully.');
    }

    public function activateBilling(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        if (! $site->isFree()) {
            return back()->with('success', 'Your plan is already active.');
        }

        $user = $request->user();
        if (! $user->hasDefaultPaymentMethod() && ! $site->agency_id) {
            return back()->withErrors(['billing' => 'Please add a payment method before activating a plan.']);
        }

        $this->billingService->activateBilling($site, $user);

        return back()->with('success', 'Plan activated — MariaDB and other paid features are now unlocked.');
    }

    public function setAddons(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'redis_enabled' => ['boolean'],
            'solr_enabled' => ['boolean'],
        ]);

        $update = [
            'redis_enabled' => $request->boolean('redis_enabled'),
            'solr_enabled' => $request->boolean('solr_enabled'),
        ];
        // Solr addon billing follows the toggle: enabling Solr activates the addon flag,
        // disabling deactivates it. (Stripe sync left as a follow-up similar to storage.)
        $update['solr_addon_active'] = $update['solr_enabled'];

        $site->update($update);
        $this->restartAllEnvs($site, 'addon toggle');

        return back()->with('success', 'Addons updated and env containers restarted to apply.');
    }

    public function emailSettings(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return view('sites.email-settings', compact('site'));
    }

    public function setEmailSettings(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $validated = $request->validate([
            'mode' => ['required', 'in:platform,custom'],
            'smtp_host' => ['required_if:mode,custom', 'nullable', 'string', 'max:253'],
            'smtp_port' => ['required_if:mode,custom', 'nullable', 'integer', 'min:1', 'max:65535'],
            'smtp_username' => ['nullable', 'string', 'max:255'],
            'smtp_password' => ['nullable', 'string', 'max:1024'],
            'smtp_encryption' => ['nullable', 'in:tls,ssl,none'],
            'smtp_from_address' => ['nullable', 'email'],
            'smtp_from_name' => ['nullable', 'string', 'max:120'],
        ]);

        $update = [
            'email_use_platform_relay' => $validated['mode'] === 'platform',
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
        $this->restartAllEnvs($site, 'email config change');

        return back()->with('success', 'Email settings saved and env containers restarted to apply.');
    }

    /**
     * Recreate every active container for this site so it picks up changes that
     * are baked into the container at boot (sidecars, lifna.settings.php, env vars).
     * Provisioning is idempotent — see EnvironmentService::createProductionEnvironment.
     */
    private function restartAllEnvs(Site $site, string $reason): void
    {
        $provisioner = app(\App\Services\SiteProvisioningService::class);
        $recorder = app(\App\Services\ActionRecorder::class);
        foreach ($site->environments()->whereNotNull('server_path')->get() as $env) {
            $action = $recorder->start('restart', $site, $env, request()->user(), "Auto-restart {$env->name} ({$reason})");
            try {
                $provisioner->createEnvironment($site, $env);
                $action->succeed("Restarted {$env->name} after {$reason}.");
            } catch (\Throwable $e) {
                $action->fail("Auto-restart failed: {$e->getMessage()}");
            }
        }
    }

    public function envVars(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return view('sites.env-vars', [
            'site' => $site,
            'envVars' => $site->getEnvVarsDecrypted(),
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
}
