<?php

namespace App\Http\Controllers;

use App\Enums\WorkspaceBillingState;
use App\Jobs\ProvisionSiteJob;
use App\Jobs\RefreshDrupalInstallStateJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\EnvironmentWorkerRun;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\BillingService;
use App\Services\BunnyCdnService;
use App\Services\CurrentTeam;
use App\Services\Demo\DemoMode;
use App\Services\DomainVerifier;
use App\Services\EnvFileParser;
use App\Services\EnvironmentCommandService;
use App\Services\EnvironmentMoveService;
use App\Services\EnvironmentWorkerService;
use App\Services\EnvVariableBulkEditor;
use App\Services\EnvVariableOverview;
use App\Services\GitHubService;
use App\Services\LifnaManagedCron;
use App\Services\LocalDocker;
use App\Services\PodPlacementService;
use App\Services\RepositoryConnectionService;
use App\Services\SiteBuildStepService;
use App\Services\SiteCardSummary;
use App\Services\SiteCdnSetup;
use App\Services\SiteProvisioningService;
use App\Services\StagingServerService;
use App\Services\VisitorCountService;
use App\Services\WorkspaceBillingService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

class SiteController extends Controller
{
    // The newest Production deployment of the site failed: the card asks for attention, so the count and order agree.
    private const string FAILED_PRODUCTION_DEPLOY = "select 1 from deployments d join environments e on e.id = d.environment_id where d.site_id = sites.id and e.type = 'production' and d.status = 'failed' and d.id = (select max(d2.id) from deployments d2 where d2.environment_id = d.environment_id)";

    /** @param Builder<Site> $query */
    private function needsYou(Builder $query): void
    {
        $query->where('status', 'failed')
            ->orWhereRaw('exists (' . self::FAILED_PRODUCTION_DEPLOY . ')')
            ->orWhereHas('queuedDeployments')
            ->orWhereHas('openPilotTasks');
    }

    public function __construct(
        private readonly BillingService $billingService,
        private readonly GitHubService $github,
        private readonly PodPlacementService $placement,
    ) {}

    public function index(Request $request, CurrentTeam $currentTeam, VisitorCountService $visitors)
    {
        $user = $this->signedInUser($request);
        $isAdmin = $user->isAdmin();

        $sites = ($isAdmin ? Site::query() : $currentTeam->sites($user))
            ->with(['currentUsage', 'environments.server', 'user', 'agency', 'server', 'primaryDomain'])
            ->withCount(['environments', 'queuedDeployments', 'openPilotTasks']);

        $filters = [
            'q' => trim($request->string('q')->toString()),
            'show' => in_array($request->query('show'), ['attention', 'shared', 'dedicated'], true) ? (string) $request->query('show') : 'all',
            'sort' => in_array($request->query('sort'), ['name', 'newest'], true) ? (string) $request->query('sort') : 'attention',
        ];
        $hasSites = (clone $sites)->exists();
        $total = (clone $sites)->count();
        $team = $isAdmin ? null : $currentTeam->for($user);

        if ($filters['q'] !== '') {
            $term = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']) . '%';
            $sites->where(fn ($query) => $query->where('name', 'like', $term)->orWhere('slug', 'like', $term)->orWhere('custom_domain', 'like', $term));
        }

        if ($filters['show'] === 'shared') {
            $sites->where(fn ($query) => $query->where('hosting', '!=', 'dedicated')->orWhereNull('hosting'));
        } elseif ($filters['show'] === 'dedicated') {
            $sites->where('hosting', 'dedicated');
        }

        if ($filters['sort'] === 'name') {
            $sites->orderBy('name');
        }
        $sites->latest();

        if ($isAdmin) {
            // The admin table spans every workspace, so it stays a database query, newest first.
            if ($filters['show'] === 'attention') {
                $sites->where($this->needsYou(...));
            }
            $needYou = (clone $sites)->where($this->needsYou(...))->count();
            $page = $sites->paginate(12)->withQueryString();
        } else {
            [$page, $needYou] = $this->customerSites($request, $sites, $filters);
        }

        return view('sites.index', [
            'sites' => $page,
            'traffic' => $isAdmin ? $visitors->monthToDate(array_values(array_map(fn (Site $site): int => $site->id, $page->items()))) : [],
            'isAdmin' => $isAdmin,
            'filters' => $filters,
            'hasSites' => $hasSites,
            'total' => $total,
            'needYou' => $needYou,
            'spaceName' => $team instanceof Team ? $team->name : null,
        ]);
    }

    /**
     * A workspace's sites, counted, filtered and ordered by what each card itself says needs a person, so the
     * "N need you" line, the Needs you filter and the order always agree with the cards.
     *
     * @param  Builder<Site>  $sites
     * @param  array{q: string, show: string, sort: string}  $filters
     * @return array{0: LengthAwarePaginator<int, Site>, 1: int}
     */
    private function customerSites(Request $request, Builder $sites, array $filters): array
    {
        $cards = app(SiteCardSummary::class);
        $ranked = $sites->get()->values()->map(function (Site $site, int $index) use ($cards): array {
            $needs = $cards->for($site)['needs'] ?? [];
            $keys = collect(is_array($needs) ? $needs : [])->pluck('key');
            $rank = match (true) {
                $keys->intersect(['setup-failed', 'deploy-failed'])->isNotEmpty() => 0,
                $keys->isNotEmpty() => 1,
                default => 2,
            };

            return ['site' => $site, 'rank' => $rank, 'index' => $index];
        });
        $needYou = $ranked->where('rank', '<', 2)->count();

        if ($filters['show'] === 'attention') {
            $ranked = $ranked->where('rank', '<', 2);
        }
        if ($filters['sort'] === 'attention') {
            $ranked = $ranked->sortBy([['rank', 'asc'], ['index', 'asc']]);
        }

        $perPage = 12;
        $current = max(1, $request->integer('page', 1));
        /** @var \Illuminate\Support\Collection<int, Site> $items */
        $items = $ranked->pluck('site')->slice(($current - 1) * $perPage, $perPage)->values();
        /** @var LengthAwarePaginator<int, Site> $page */
        $page = new LengthAwarePaginator(
            $items,
            $ranked->count(),
            $perPage,
            $current,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return [$page, $needYou];
    }

    public function create(Request $request, CurrentTeam $currentTeam)
    {
        $user = $this->signedInUser($request);
        $workspace = $currentTeam->workspace($user);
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

        $dedicatedServers = Server::usableIn($workspace, $user)
            ->withCount('environments')
            ->orderBy('name')
            ->get();
        $hasPreviewServers = $dedicatedServers->contains(fn (Server $server): bool => ! $server->takesLiveSites());
        $stagingServers = $dedicatedServers->filter(fn (Server $server): bool => $server->takesTestCopies())->values();
        $dedicatedServers = $dedicatedServers->filter(fn (Server $server): bool => $server->takesLiveSites())->values();

        return view('sites.create', [
            'isFirstSite' => $isFirstSite,
            'githubRepositories' => $githubRepositories,
            'githubError' => $githubError,
            'githubInstallUrl' => $this->github->installUrl(),
            'phpVersions' => Site::phpVersionsForNewSites(),
            'starters' => Site::starters(),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'needsOwnServer' => $this->placement->needsOwnServer(),
            'dedicatedServers' => $dedicatedServers,
            'hasPreviewServers' => $hasPreviewServers,
            'stagingServers' => $stagingServers,
            'githubReadyServerIds' => $dedicatedServers
                ->filter(fn (Server $server): bool => $this->placement->serverCanHost($server, 'github'))
                ->pluck('id')
                ->all(),
            'planIncludesSites' => ! in_array(app(WorkspaceBilling::class)->state($workspace), [WorkspaceBillingState::NotApplied, WorkspaceBillingState::NoPlan], true),
            'changesPaused' => app(WorkspaceBilling::class)->changeRefusal($workspace),
        ]);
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
            'server_id' => [Rule::requiredIf($this->placement->needsOwnServer()), 'nullable', 'integer'],
            'staging_server_id' => ['nullable', 'integer'],
        ], [
            'server_id.required' => 'Pick one of your servers for this site, or order one first.',
        ]);

        $dedicated = null;
        if ($this->placement->needsOwnServer()) {
            $dedicated = Server::whereKey($validated['server_id'])->usableIn($currentTeam->workspace($user), $user)->first();
            if (! $dedicated instanceof Server) {
                return back()->withInput()->withErrors(['server_id' => 'Choose one of your servers.']);
            }
        }

        app(WorkspaceBilling::class)->assertCanAdd($currentTeam->workspace($user));

        $refusal = $this->placement->newSiteRefusal($validated['type'], $dedicated);
        if ($refusal !== null) {
            return back()->withInput()->withErrors(['server_id' => $refusal]);
        }

        // The same server for both is what no staging server means.
        $stagingId = (int) ($validated['staging_server_id'] ?? 0);
        $staging = null;
        if ($dedicated instanceof Server && $stagingId !== 0 && $stagingId !== $dedicated->id) {
            $staging = Server::whereKey($stagingId)->usableIn($currentTeam->workspace($user), $user)->first();
            $refusal = $staging instanceof Server ? app(StagingServerService::class)->refusal($staging, $validated['type']) : 'Choose one of your servers for staging.';
            if ($refusal !== null) {
                return back()->withInput()->withErrors(['staging_server_id' => $refusal]);
            }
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
            'staging_server_id' => $staging?->id,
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
            'billing_status' => $dedicated instanceof Server ? 'server' : 'free',
            'trial_ends_at' => $dedicated instanceof Server ? null : now()->addDays(config('lifna.free_trial_days')),
        ]);

        // A customer or team on a free plan gets the new site free too.
        app(\App\Services\BillingDealService::class)->apply([$site]);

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

        $branches = $this->branchesFor($site);

        $user = $this->signedInUser(request());

        return view('sites.show', [
            'site' => $site,
            'branches' => $branches,
            'podHosting' => $user->isAdmin() ? $moves->hostingOverview($site) : null,
        ]);
    }

    /** The environment tree: the live site with the test and preview copies that branch from it. */
    public function environments(Request $request, string $slug): View|RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        // The environment picker on an environment's own page submits here, so it works without JavaScript.
        if ($request->filled('env')) {
            $picked = Environment::query()->whereBelongsTo($site)->where('slug', $request->string('env')->toString())->first();
            if ($picked instanceof Environment) {
                return redirect()->route('environments.show', [$site->slug, $picked->slug]);
            }
        }
        $site->load(['environments']);
        $this->refreshInstallStateIfStale($site);

        return view('sites.environments', ['site' => $site, 'branches' => $this->branchesFor($site)]);
    }

    /**
     * Branches a new environment could be made from: GitHub first, then the production checkout.
     *
     * @return array<int|string, mixed>
     */
    private function branchesFor(Site $site): array
    {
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

        return $branches;
    }

    public function settings(string $slug, EnvVariableOverview $overview, EnvVariableBulkEditor $editor, LifnaManagedCron $cron, EnvironmentWorkerService $workers, RepositoryConnectionService $connections, StagingServerService $staging)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $site->load(['domains', 'primaryDomain', 'integrations', 'environments']);
        $this->allowCardCheckoutRedirect($site);

        $environments = $overview->environments($site)->reject(fn (Environment $env): bool => $env->type === 'update')->values();
        $tab = request()->string('tab')->toString();
        // Older links name the variables scope with ?vars=; "site" is the site-wide scope, which only variables have.
        $envKey = request()->string('env')->toString() ?: request()->string('vars')->toString();
        $siteWide = $envKey === 'site' && in_array($tab, ['', 'variables'], true);
        $settingsEnv = $siteWide ? null : ($environments->firstWhere('slug', $envKey) ?? $environments->first());

        return view('sites.settings', [
            'site' => $site,
            'settingsEnvironments' => $environments,
            'settingsEnv' => $settingsEnv instanceof Environment ? $settingsEnv : null,
            'variables' => $this->variablesTabData($site, $settingsEnv instanceof Environment ? $settingsEnv : null, $overview, $editor),
            'workersTab' => $settingsEnv instanceof Environment ? $this->workersTabData($settingsEnv, $cron, $workers) : null,
            'phpVersions' => $site->phpVersionChoices(),
            'needsCardToActivate' => $this->billingService->needsCardToActivate($site, $this->signedInUser(request())),
            'repository' => $this->repositoryCard($site, $connections),
            'stagingChoices' => $staging->choices($site, $this->signedInUser(request())),
            'stagingElsewhere' => $staging->elsewhere($site)->pluck('name')->all(),
        ]);
    }

    /**
     * @return array{connecting: ?Action, refusal: ?string, last_failure: mixed, choices: array<mixed>, error: ?string, install_url: ?string}
     */
    private function repositoryCard(Site $site, RepositoryConnectionService $connections): array
    {
        $user = $this->signedInUser(request());
        $connecting = $connections->inProgress($site);
        $refusal = $connecting instanceof Action ? null : $connections->refusal($site);
        $choices = [];
        $error = null;

        $lastAttempt = blank($site->git_remote_url) && ! $connecting instanceof Action
            ? Action::query()
                ->where('site_id', $site->id)
                ->where('type', RepositoryConnectionService::ACTION_TYPE)
                ->where('created_at', '>=', now()->subDay())
                ->latest('id')
                ->first()
            : null;

        if ($refusal === null && ! $connecting instanceof Action && $user->hasGithubConnection()) {
            try {
                $choices = $this->github->repositories($user);
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        return [
            'connecting' => $connecting,
            'refusal' => $refusal,
            'last_failure' => $lastAttempt?->status === 'failed' ? $lastAttempt->message : null,
            'choices' => $choices,
            'error' => $error,
            'install_url' => $this->github->installUrl(),
        ];
    }

    /** @return array<string, mixed> */
    private function variablesTabData(Site $site, ?Environment $env, EnvVariableOverview $overview, EnvVariableBulkEditor $editor): array
    {
        if (! $env instanceof Environment) {
            return [
                'text' => $editor->maskedText($site->getEnvVarsDecrypted()),
                'count' => count($site->getEnvVarsDecrypted()),
                'inherited' => [],
                'inheritedFrom' => (object) [],
                'overriddenIn' => (object) $overview->overriddenIn($site),
                'pending' => null,
                'bulkUrl' => route('sites.bulk-env-vars', $site->slug),
                'previewUrl' => route('sites.preview-bulk-env-vars', $site->slug),
                'exportUrl' => route('sites.export-env-vars', $site->slug),
                'exampleKey' => array_key_first($site->getEnvVarsDecrypted()) ?? 'STRIPE_SECRET_KEY',
            ];
        }

        $baseline = $env->envVarsAreStaged() ? ($env->getPendingEnvVarsDecrypted() ?? $env->getEnvVarsDecrypted()) : $env->getEnvVarsDecrypted();
        $pending = $env->getPendingEnvVarsDecrypted() !== null ? $env->envVarPendingDiff() : null;

        $inherited = $overview->environmentRows($site, $env)['inherited'];

        return [
            'text' => $editor->maskedText($baseline),
            'count' => count($baseline),
            'inherited' => $inherited,
            'inheritedFrom' => (object) $editor->inheritedSources($site, $env),
            'overriddenIn' => (object) $overview->overriddenIn($site, $env),
            'pending' => $pending !== null && array_merge(...array_values($pending)) !== [] ? $pending : null,
            'bulkUrl' => route('environments.bulk-env-vars', [$site->slug, $env->slug]),
            'previewUrl' => route('environments.preview-bulk-env-vars', [$site->slug, $env->slug]),
            'exportUrl' => route('environments.export-env-vars', [$site->slug, $env->slug]),
            'exampleKey' => array_key_first($baseline) ?? ($inherited[0]['key'] ?? 'STRIPE_SECRET_KEY'),
        ];
    }

    /** @return array<string, mixed> */
    private function workersTabData(Environment $env, LifnaManagedCron $cron, EnvironmentWorkerService $workers): array
    {
        $all = $env->workers()->orderBy('name')->get();
        $continuous = $all->filter(fn (EnvironmentWorker $worker): bool => $worker->isContinuous())->values();
        $jobs = $all->filter(fn (EnvironmentWorker $worker): bool => $worker->isSchedule())->values();
        $statuses = $continuous->isNotEmpty() ? $workers->statuses($env) : [];
        $latestRuns = EnvironmentWorkerRun::query()->whereIn('environment_worker_id', $jobs->pluck('id'))
            ->whereIn('id', EnvironmentWorkerRun::query()->selectRaw('max(id)')->groupBy('environment_worker_id'))
            ->get()->keyBy('environment_worker_id');

        return [
            'workers' => $continuous,
            'jobs' => $jobs,
            'statuses' => $statuses,
            'workerStates' => $continuous->mapWithKeys(fn (EnvironmentWorker $worker): array => [$worker->id => $workers->workerState($worker, $env, $statuses)])->all(),
            'jobStates' => $jobs->mapWithKeys(fn (EnvironmentWorker $job): array => [$job->id => $workers->jobState($job, $latestRuns->get($job->id))])->all(),
            'supportsWorkers' => app(SiteProvisioningService::class)->supportsWorkers($env),
            'processesInUse' => array_sum($continuous->filter(fn (EnvironmentWorker $worker): bool => $worker->enabled)->map(fn (EnvironmentWorker $worker): int => (int) $worker->processes)->all()),
            'processLimit' => EnvironmentWorker::MAX_PROCESSES_PER_ENVIRONMENT,
            'lifnaCron' => $cron->covers($env) ? ['next' => $cron->nextRunAt(), 'last' => $cron->lastRun($env)] : null,
            'lifnaCronReplaced' => $env->isProduction() && (LocalDocker::enabled() || DemoMode::enabled()) && $cron->replacedByOwnJob($env),
            'ownCron' => $all->contains(fn (EnvironmentWorker $worker): bool => $worker->isSchedule() && $worker->enabled && $worker->runsDrupalCron()),
        ];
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
            'preview_auto_start' => ['sometimes', 'boolean'],
            'preview_auto_deploy' => ['sometimes', 'boolean'],
            'preview_cleanup_on_close' => ['sometimes', 'boolean'],
        ]);

        $site->update(['preview_auto_stop_minutes' => (int) $validated['preview_auto_stop_minutes']]);
        // Unticked boxes are not sent, so the switches are only read from the form that shows them.
        if ($request->has('preview_automation')) {
            $site->update([
                'preview_auto_start' => $request->boolean('preview_auto_start'),
                'preview_auto_deploy' => $request->boolean('preview_auto_deploy'),
                'preview_cleanup_on_close' => $request->boolean('preview_cleanup_on_close'),
            ]);
            // Existing previews follow the setting too, so it means the same thing for every preview on the site.
            Environment::query()->where('site_id', $site->id)->where('type', 'preview')
                ->update(['deploy_mode' => $site->preview_auto_deploy ? 'auto' : 'manual']);
        }

        return back()->with('success', 'Previews now ' . ($site->preview_auto_stop_minutes > 0 ? 'stop after ' . $site->previewAutoStopLabel() . '.' : 'keep running until you stop or remove them.'));
    }

    public function domains(string $slug): View
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $site->load(['domains', 'primaryDomain']);

        return view('sites.domains', ['site' => $site]);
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

        // Before the first check, so the record people copy never changes under them.
        $addressReady = ! $site->needsCdnForDomains()
            || ! app(BunnyCdnService::class)->configured()
            || app(SiteCdnSetup::class)->run($site, $user);
        $domain->unsetRelation('site');

        app(DomainVerifier::class)->verifySiteDomain($domain);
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

        if (! $addressReady) {
            return back()->with('warning', "{$domainName} is added, but the address to point it at is not ready. Choose Set up the address to try again.");
        }

        return back()->with('success', $domain->verified
            ? "{$domainName} is added and connected."
            : "{$domainName} is added. Next, add the DNS record shown on this page.");
    }

    public function verifyDomain(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        if (! $site->custom_domain) {
            return back()->with('error', 'No custom domain configured.');
        }
        app(DomainVerifier::class)->verify($site);
        $site->refresh();
        if ($site->custom_domain_verified) {
            $this->finalizeVerifiedDomain($site);
        }

        return $this->domainCheckResponse([(string) $site->custom_domain => (bool) $site->custom_domain_verified]);
    }

    public function verifySiteDomain(string $slug, SiteDomain $domain): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        return $this->domainCheckResponse([$domain->domain => $this->checkSiteDomain($site, $domain)]);
    }

    public function verifyWaitingDomains(string $slug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $results = [];
        foreach (SiteDomain::query()->whereBelongsTo($site)->where('verified', false)->orderByDesc('is_primary')->get() as $domain) {
            $results[$domain->domain] = $this->checkSiteDomain($site, $domain);
        }

        return $this->domainCheckResponse($results);
    }

    private function checkSiteDomain(Site $site, SiteDomain $domain): bool
    {
        app(DomainVerifier::class)->verifySiteDomain($domain);
        $domain->refresh();
        if ($domain->is_primary) {
            $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));
        }
        if ($domain->verified) {
            $this->finalizeVerifiedDomain($this->refreshSiteWithPrimary($site), $domain);
        }

        return $domain->verified;
    }

    /** @param  array<string, bool>  $results  domain => connected */
    private function domainCheckResponse(array $results): RedirectResponse
    {
        $waiting = array_keys(array_filter($results, fn (bool $connected): bool => ! $connected));
        if ($waiting === []) {
            return back()->with('success', count($results) === 1 ? array_key_first($results) . ' is connected.' : 'All domains are connected.');
        }

        return back()->with('info', 'Still waiting for DNS on ' . implode(' and ', $waiting) . '. New records can take a while to show up.');
    }

    public function setPrimaryDomain(string $slug, SiteDomain $domain): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $this->ensureDomainBelongsToSite($site, $domain);

        if (! $domain->verified) {
            return back()->withErrors(['custom_domain' => 'Connect this domain before making it primary.']);
        }

        $site->domains()->update(['is_primary' => false]);
        $domain->update(['is_primary' => true]);
        $this->syncPrimaryDomainMirror($this->refreshSiteWithPrimary($site));

        app(\App\Services\TraefikRouter::class)->regenerate();
        if ($site->hasBunnyCdn()) {
            try {
                $bunny = app(BunnyCdnService::class);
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

        return back()->with('success', "{$domain->domain} is now the primary domain.");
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
                $bunny = app(BunnyCdnService::class);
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
        if (! DemoMode::enabled() && $this->billingService->needsCardToActivate($site, $user)) {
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
            ->with('success', 'Live plan active. You can now add a custom domain.');
    }

    public function setAddons(Request $request, string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $request->validate([
            'redis_enabled' => ['boolean'],
            'meilisearch_enabled' => ['boolean'],
            'rabbitmq_enabled' => ['boolean'],
        ]);

        $meilisearch = $request->boolean('meilisearch_enabled');
        if ($meilisearch && ! $site->meilisearch_enabled && $site->isFree()) {
            return back()->withErrors(['meilisearch_enabled' => 'Meilisearch is a paid add-on. Activate a plan to turn it on.']);
        }
        $rabbitmq = $request->boolean('rabbitmq_enabled');
        if ($rabbitmq && ! $site->rabbitmq_enabled && $site->isFree()) {
            return back()->withErrors(['rabbitmq_enabled' => 'RabbitMQ is a paid add-on. Activate a plan to turn it on.']);
        }

        $site->update([
            'redis_enabled' => $request->boolean('redis_enabled'),
            'meilisearch_enabled' => $meilisearch,
            'rabbitmq_enabled' => $rabbitmq,
        ]);
        $addons = app(\App\Services\SiteAddonService::class);
        $billingSynced = ! $site->wasChanged('meilisearch_enabled') || $addons->syncMeilisearch($site);
        $billingSynced = (! $site->wasChanged('rabbitmq_enabled') || $addons->syncRabbitmq($site)) && $billingSynced;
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
        ]);

        $site->update([
            'php_version' => $validated['php_version'],
        ]);

        $environments = app(\App\Services\EnvironmentService::class);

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
            if ($environments->waitsForNextStart($env)) {
                continue;
            }

            $environments->queueRestart($env, $request->user(), "Restart {$env->name} with site runtime", "Restarted {$env->name} with PHP {$validated['php_version']}.", 'Container restart failed after runtime change.');
        }

        return back()->with('success', 'Site runtime saved. Provisioned environments are restarting.');
    }

    public function updateBuildSteps(Request $request, string $slug, SiteBuildStepService $buildSteps): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        $rules = ['build_steps' => ['required', 'array']];
        foreach (array_keys(Site::BUILD_STEP_TYPES) as $type) {
            $rules["build_steps.{$type}"] = ['nullable', ...EnvironmentCommandService::scriptRules()];
        }
        $rules['build_steps_inherit'] = ['nullable', 'array'];
        $rules['build_steps_inherit.*'] = ['boolean'];
        $request->validate($rules, [], collect(Site::BUILD_STEP_TYPES)->mapWithKeys(fn (string $label, string $type): array => ["build_steps.{$type}" => "{$label} build steps"])->all());

        $scripts = [];
        foreach (array_keys(Site::BUILD_STEP_TYPES) as $type) {
            $scripts[$type] = $request->has("build_steps.{$type}") ? $request->string("build_steps.{$type}")->toString() : null;
        }
        $inherit = [];
        foreach (array_keys(Site::BUILD_STEP_TYPES) as $type) {
            if ($type !== 'production' && $request->has("build_steps_inherit.{$type}")) {
                $inherit[$type] = $request->boolean("build_steps_inherit.{$type}");
            }
        }
        $changed = $buildSteps->update($site, $request->user(), $scripts, $inherit);

        return redirect()->to(route('sites.settings', $site->slug) . '#build-commands')
            ->with('success', $changed ? 'Site-wide build steps saved. They run on the next deploy.' : 'Nothing changed.');
    }

    /** One save for everything a release of one environment runs: its build commands, the site-wide steps for its type and its deploy commands. */
    public function updateBuildSettings(Request $request, string $slug, EnvironmentCommandService $commands, SiteBuildStepService $buildSteps): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $env = Environment::query()->whereBelongsTo($site)->where('slug', $request->string('env')->toString())->where('type', '!=', 'update')->firstOrFail();

        $script = EnvironmentCommandService::scriptRules();
        $request->validate([
            'build_commands' => ['present', 'nullable', ...$script],
            'deploy_commands' => ['present', 'nullable', ...$script],
            'build_steps' => ['nullable', ...$script],
            'inherit_build_commands' => ['nullable', 'boolean'],
            'inherit_deploy_commands' => ['nullable', 'boolean'],
            'build_steps_inherit' => ['nullable', 'boolean'],
        ], [], ['build_steps' => 'site-wide build steps']);

        $type = array_key_exists($env->type, Site::BUILD_STEP_TYPES) ? $env->type : 'production';
        // An emptied editor arrives as null; it means "run nothing", not "use the defaults".
        $changedCommands = $commands->update(
            $env,
            $request->user(),
            $request->string('build_commands')->toString(),
            $request->string('deploy_commands')->toString(),
            $request->has('inherit_build_commands') ? $request->boolean('inherit_build_commands') : null,
            $request->has('inherit_deploy_commands') ? $request->boolean('inherit_deploy_commands') : null,
        );
        $changedSteps = $buildSteps->update(
            $site,
            $request->user(),
            [$type => $request->has('build_steps') ? $request->string('build_steps')->toString() : null],
            $type !== 'production' && $request->has('build_steps_inherit') ? [$type => $request->boolean('build_steps_inherit')] : [],
        );

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $env->slug])
            ->with('success', $changedCommands || $changedSteps ? "Saved. The new commands run on the next release of {$env->name}." : 'Nothing changed.');
    }

    public function emailSettings(string $slug)
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return redirect()->route('sites.settings', $site->slug);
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

        return back()->with('success', 'Site access settings saved. Environments are restarting to apply them.');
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

    public function envVars(string $slug): RedirectResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);

        return redirect()->route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'site']);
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

        $values = $site->getEnvVarsDecrypted();

        return $this->secretResponse(['text' => $parser->serialize($values), 'values' => (object) $values]);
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
        $validator = validator($request->only('env_text', 'replace', 'confirm_removals'), [
            'env_text' => ['nullable', 'string', 'max:200000'],
            'replace' => ['nullable', 'boolean'],
            'confirm_removals' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            return back()->withErrors($validator, 'bulk');
        }
        if (trim($request->string('env_text')->toString()) === '' && ! $request->boolean('replace')) {
            return back()->withErrors(['env_text' => 'Add at least one KEY=value line.'], 'bulk');
        }

        $plan = $editor->plan($request->string('env_text')->toString(), $site->getEnvVarsDecrypted(), $request->boolean('replace'));

        if ($plan['errors'] !== []) {
            return back()->withErrors(array_map(fn (array $e): string => "Line {$e['line']}: {$e['message']}", $plan['errors']), 'bulk');
        }
        if ($plan['removed'] !== [] && ! $request->boolean('confirm_removals')) {
            return back()->withErrors(['confirm_removals' => 'Confirm removing ' . implode(', ', array_column($plan['removed'], 'key')) . ' before saving.'], 'bulk');
        }
        if ($editor->changeCount($plan) === 0) {
            return back()->with('success', 'Nothing to change. Every pasted value matches what is already set.');
        }

        $site->setEnvVarsAttribute($plan['result'] ?: null);
        $site->save();

        return back()->with('success', 'Saved ' . $editor->summary($plan) . ' on the project. Environments pick them up on their next restart.');
    }

    public function revealEnvVar(string $slug, string $key): JsonResponse
    {
        $site = $this->getSiteForUser($slug);
        $this->authorize('update', $site);
        $vars = $site->getEnvVarsDecrypted();
        if (! array_key_exists($key, $vars)) {
            abort(404);
        }

        return $this->secretResponse(['key' => $key, 'value' => $vars[$key]]);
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
        // Demo sites have no real Drupal behind them: the simulated check always says installed, which would flip seeded "setup not finished" sites to live.
        if (DemoMode::enabled()) {
            return;
        }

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
