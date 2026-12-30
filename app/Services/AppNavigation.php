<?php

namespace App\Services;

use App\Enums\WorkspaceBillingState;
use App\Models\Environment;
use App\Models\FeatureRequest;
use App\Models\Server;
use App\Models\Site;
use App\Models\SupportTicket;
use App\Models\Team;
use App\Models\TeamMembership;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * What the app shell shows: the team's areas in the team sidebar, the current site's sections in the site sidebar,
 * and the lists behind the team and site switchers. Every item is ['key', 'label', 'icon', 'href', 'active'] plus an
 * optional 'count' and 'countLabel'.
 */
class AppNavigation
{
    private const array SITE_ROUTES = ['sites.*', 'environments.*', 'deployments.*', 'actions.*', 'backups.*', 'security-updates.*', 'exports.*'];

    /** The keys are in links and bookmarks, so they stay as they are when a section gets a better name. */
    public const array SETTINGS_SECTIONS = [
        'plan' => 'General',
        'build' => 'Deployment',
        'services' => 'Runtime',
        'variables' => 'Variables and secrets',
        'workers' => 'Workers and jobs',
        'email' => 'Integrations',
        'access' => 'Access and security',
        'export' => 'Export and delete',
    ];

    public function __construct(
        private readonly CurrentTeam $currentTeam,
        private readonly RadarService $radar,
        private readonly Request $request,
        private readonly WorkspaceBilling $billing,
        private readonly PlanCatalogue $plans,
        private readonly BillingDealResolver $deals,
        private readonly SiteOverview $overview,
        private readonly SelectedEnvironment $environment,
    ) {}

    /** Shown on every page until the open workspace has a plan, to whoever can choose one. The pages that list the plans don't need it. */
    public function planPrompt(User $user): ?string
    {
        if (! $this->plans->checkoutOpen() || $this->request->routeIs('workspace.setup', 'workspace.subscription', 'workspace.subscription.*', 'workspace.overview')) {
            return null;
        }
        $workspace = $this->currentTeam->workspace($user);
        $state = $this->billing->state($workspace);
        $ended = $workspace->subscription()?->hasEnded() === true;
        if ($state === WorkspaceBillingState::NotApplied || ($state !== WorkspaceBillingState::NoPlan && ! $ended)
            || $workspace->roleOf($user)?->canManageMembers() !== true || $this->deals->forWorkspace($workspace)?->isFree() === true) {
            return null;
        }
        $who = $workspace->team_id !== null ? $workspace->name() : null;

        return $ended ? ($who === null ? 'Your plan has ended.' : "{$who}’s plan has ended.") : ($who === null ? 'You have no plan yet.' : "{$who} has no plan yet.");
    }

    /** @return list<array<string, mixed>> */
    public function workspace(User $user): array
    {
        $items = [
            $this->item('sites', 'Sites', 'lucide:globe', route('sites.index'), ['dashboard', 'dashboard.*', ...self::SITE_ROUTES]),
        ];

        // Servers are only relevant to a workspace with dedicated hosting; shared customers can still order one from New site.
        if (config('lifna.pod.enabled') && ($this->request->routeIs('servers.*') || $this->hasDedicatedHosting($user) || $this->billing->state($this->currentTeam->workspace($user)) !== WorkspaceBillingState::NotApplied)) {
            $items[] = $this->item('servers', 'Servers', 'lucide:server', route('servers.index'), ['servers.*']);
        }

        $items[] = $this->item('usage', 'Usage and billing', 'lucide:chart-column', route($this->billing->state($this->currentTeam->workspace($user)) === WorkspaceBillingState::NotApplied ? 'workspace.usage' : 'workspace.overview'), ['workspace.usage', 'workspace.billing', 'workspace.overview', 'workspace.infrastructure', 'workspace.subscription*']);
        $items[] = $this->item('members', 'Members', 'lucide:users', route('workspace.members'), ['workspace.members', 'teams.show', 'teams.create']);

        $team = $this->currentTeam->for($user);
        if ($team instanceof Team) {
            $items[] = $this->item('team-settings', 'Team settings', 'lucide:settings', route('teams.settings', $team), ['teams.settings']);
        }

        if (config('lifna.features.client_access') && $user->isAgency()) {
            $items[] = $this->item('clients', 'Clients', 'lucide:building-2', route('agency.dashboard'), ['agency.dashboard']);
            $items[] = $this->item('agency-tasks', 'Tasks', 'lucide:list-checks', route('agency.tasks.index'), ['agency.tasks.*']);
        }

        return $items;
    }

    /**
     * Places inside a site that the sidebar doesn't list, for "Search or jump to": its environments and settings sections.
     *
     * @return list<array{label: string, href: string, icon: string, group: string}>
     */
    public function siteShortcuts(Site $site): array
    {
        $shortcuts = Environment::query()->where('site_id', $site->id)->where('type', '!=', 'update')->orderBy('created_at')->get(['id', 'name', 'slug', 'type', 'branch'])
            ->map(fn (Environment $environment): array => [
                'label' => $this->overview->environmentLabel($environment),
                'href' => route('environments.show', [$site->slug, $environment->slug]),
                'icon' => 'lucide:git-branch',
                'group' => 'Environments',
            ])->all();
        if ($this->request->user()?->can('update', $site)) {
            foreach (self::SETTINGS_SECTIONS as $tab => $label) {
                $shortcuts[] = ['label' => $label, 'href' => route('sites.settings', [$site->slug, 'tab' => $tab, ...$this->environment->parameters($site)]), 'icon' => 'lucide:settings', 'group' => 'Settings'];
            }
        }

        return array_values($shortcuts);
    }

    /**
     * The environment being worked on, for the way back to its own page. Null until one has been chosen.
     *
     * @return array{label: string, href: string, icon: string}|null
     */
    public function currentEnvironment(Site $site): ?array
    {
        $environment = $this->environment->for($site);

        return $environment instanceof Environment ? [
            'label' => $this->overview->environmentLabel($environment),
            // These pages are about the whole site, so the environment is only where someone was, not what they act on.
            'remembered' => request()->routeIs('sites.show', 'sites.environments', 'sites.domains', 'sites.usage', 'sites.support-access'),
            'href' => route('environments.show', [$site->slug, $environment->slug]),
            'icon' => match ($environment->type) {
                'production' => 'lucide:globe',
                'development' => 'lucide:flask-conical',
                'update' => 'lucide:shield-check',
                default => 'lucide:git-pull-request',
            },
        ] : null;
    }

    /** @return list<array<string, mixed>> */
    public function site(Site $site): array
    {
        $securityTasks = $site->openPilotTasks()->with(['finding', 'findings'])->get();
        $severity = $securityTasks
            ->map(fn ($task): ?string => $task->highestSeverity())
            ->filter()
            ->sortByDesc(fn ($level): int => ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1][$level] ?? 0)
            ->first();

        // Every section carries the chosen environment, site-wide ones too, so coming back from them returns to it.
        $env = $this->environment->parameters($site);
        // A count beside a section is for the environment that section opens on, so it never claims another one's problems.
        $shown = $this->environment->for($site) ?? $site->selectableEnvironments()->first();
        $shownName = $shown instanceof Environment ? $this->overview->environmentLabel($shown) : 'Production';
        $deployReady = $shown instanceof Environment ? $shown->pendingDeployments()->count() : 0;

        $items = [
            $this->item('overview', 'Overview', 'lucide:layout-dashboard', route('sites.show', [$site->slug, ...$env]), ['sites.show']),
            $this->item('deployments', 'Deployments', 'lucide:rocket', route('deployments.index', [$site->slug, ...$env]), ['deployments.*'], $deployReady, trans_choice(
                '{1} :count deploy waiting for release to :environment|[2,*] :count deploys waiting for release to :environment',
                $deployReady,
                ['environment' => $shownName],
            )),
            $this->item('environments', 'Environments', 'lucide:git-branch', route('sites.environments', [$site->slug, ...$env]), ['sites.environments', 'environments.show']),
        ];

        // Monitoring is always there: health checks and Drupal logs work even where error tracking is switched off.
        $issues = $this->radar->enabled() ? $this->radar->activeIssueCount($site, $shown) : 0;
        $items[] = $this->item('monitoring', 'Monitoring', 'lucide:activity', route('sites.radar', [$site->slug, ...$env]), [
            'sites.radar', 'environments.issues', 'environments.issues.*', 'environments.drupal-logs', 'environments.performance',
        ], $issues, trans_choice('{1} :count open error on :environment in the last day|[2,*] :count open errors on :environment in the last day', $issues, ['environment' => $shownName]));

        $items[] = $this->item('backups', 'Backups', 'lucide:archive', route('sites.backups', [$site->slug, ...$env]), ['sites.backups', 'backups.*']);

        // The same permission as the page itself, so people who may only look do not get a link that refuses them.
        if ($this->request->user()?->can('update', $site)) {
            $items[] = $this->item('export', 'Data and local development', 'lucide:laptop', route('exports.create', [$site->slug, ...$env]), ['exports.*']);
        }

        $securityLabel = $securityTasks->count() . ' ' . str('security update')->plural($securityTasks->count()) . ' pending'
            . (in_array($severity, ['critical', 'high'], true) ? ', ' . $severity . ' severity' : '');
        $items[] = $this->item('security', 'Security', 'lucide:shield-check', route('security-updates.index', [$site->slug, ...$env]), ['security-updates.*'], $securityTasks->count(), $securityLabel);

        if (config('lifna.features.site_tasks')) {
            $items[] = $this->item('tasks', 'Tasks', 'lucide:list-checks', route('sites.tasks.index', [$site->slug, ...$env]), ['sites.tasks.*']);
        }

        if ($this->request->user()?->can('update', $site)) {
            $waitingDomains = $site->domains()->where('domain_status', '!=', 'verified')->count();
            $items[] = $this->item('domains', 'Domains', 'lucide:link', route('sites.domains', [$site->slug, ...$env]), ['sites.domains'], $waitingDomains, trans_choice(
                '{1} :count domain is waiting for DNS|[2,*] :count domains are waiting for DNS',
                $waitingDomains,
            ));
        }

        $items[] = $this->item('usage', 'Usage', 'lucide:chart-column', route('sites.usage', [$site->slug, ...$env]), ['sites.usage']);

        // Settings needs the update permission, so people who may only look (viewers, clients) do not get a link that refuses them.
        if ($this->request->user()?->can('update', $site)) {
            $items[] = $this->item('settings', 'Settings', 'lucide:settings', route('sites.settings', [$site->slug, ...$env]), ['sites.settings', 'sites.support-access', 'sites.email', 'sites.workers.*', 'sites.jobs.*']);
        }

        return $items;
    }

    /**
     * The site switcher. Switching keeps the section you are on when that section's address needs only the site.
     *
     * @return list<array{name: string, href: string, host: string, description: string, current: bool}>
     */
    public function sites(User $user, ?Site $current): array
    {
        $route = $this->request->route();
        // Only a section whose address needs nothing but the site can be kept when switching.
        $section = $current instanceof Site && $route instanceof Route && $route->parameterNames() === ['slug'] && $this->request->isMethod('GET') ? $route->getName() : null;
        $domain = config()->string('lifna.domain');
        $podDomain = config('lifna.pod.domain');
        $podDomain = is_string($podDomain) && $podDomain !== '' ? $podDomain : $domain;

        return array_values($this->currentTeam->sites($user)->orderBy('name')
            ->withCount(['queuedDeployments', 'openPilotTasks'])
            // Sites on a server live under the Pod domain; one query answers that for the whole list.
            ->withExists(['environments as on_pods' => fn ($query) => $query->whereHas('server', fn ($server) => $server->where('provider', '!=', 'local'))])
            ->get(['id', 'slug', 'name', 'custom_domain'])
            ->map(fn (Site $site): array => [
                'name' => $site->name,
                'href' => route($section ?? 'sites.show', $site->slug),
                'host' => $site->custom_domain ?: $site->slug . '.' . ($site->getAttribute('on_pods') ? $podDomain : $domain),
                // What is waiting on a site shows in the switcher, so you can see where to go next.
                'description' => implode(' · ', array_filter([
                    $site->custom_domain ?: $site->slug . '.' . ($site->getAttribute('on_pods') ? $podDomain : $domain),
                    $site->queued_deployments_count > 0 ? 'deploy waiting' : null,
                    $site->open_pilot_tasks_count > 0
                        ? $site->open_pilot_tasks_count . ' security ' . str('update')->plural($site->open_pilot_tasks_count) . ' open'
                        : null,
                ])),
                'current' => $current?->id === $site->id,
            ])->all());
    }

    /**
     * Teams change with a POST, so each entry carries the form action instead of a link.
     *
     * @return array{current: string, teams: list<array{name: string, action: string, description: string, current: bool}>, settings: ?string}
     */
    public function teams(User $user): array
    {
        $current = $this->currentTeam->for($user);
        $teams = [[
            'name' => 'Personal',
            'action' => route('teams.switch'),
            'description' => 'Just you',
            'current' => ! $current instanceof Team,
        ]];

        foreach ($user->teams()->orderBy('name')->get() as $team) {
            $membership = $team->getRelationValue('membership');
            $teams[] = [
                'name' => $team->name,
                'action' => route('teams.switch', $team),
                'description' => $membership instanceof TeamMembership ? $membership->role->label() : 'Member',
                'current' => $current?->id === $team->id,
            ];
        }

        return [
            'current' => $current->name ?? 'Personal',
            'teams' => $teams,
            'settings' => $current instanceof Team ? route('teams.settings', $current) : null,
        ];
    }

    /** Whether the signed-in workspace owns a dedicated server or runs any of its sites on one. */
    public function hasDedicatedHosting(User $user): bool
    {
        if (Server::ownedBy($user)->where('status', '!=', 'revoked')->exists()) {
            return true;
        }

        return $this->currentTeam->sites($user)->where('hosting', 'dedicated')->exists();
    }

    /**
     * The workspace a page belongs to: a site's pages show the site's sections, team pages the team's, and pages
     * that belong to neither (account, help) show no sidebar.
     *
     * @param  list<array<string, mixed>>  $workspaceNav
     */
    public function context(?Site $site, array $workspaceNav, bool $onAdmin): string
    {
        return match (true) {
            $onAdmin => 'admin',
            $site instanceof Site => 'site',
            $this->request->routeIs('account.show', 'account.two-factor.*', 'account.password.*') => 'account',
            collect($workspaceNav)->contains('active', true) => 'team',
            default => 'none',
        };
    }

    /**
     * The account's own sections, shown in the sidebar on account pages. The two-factor and password pages belong to
     * Security.
     *
     * @return list<array<string, mixed>>
     */
    public function account(): array
    {
        $tab = $this->request->routeIs('account.show') ? (string) $this->request->query('tab', 'profile') : null;
        $onSecurityPage = $this->request->routeIs('account.two-factor.*', 'account.password.*');

        return array_map(fn (array $section): array => [
            'key' => 'account-' . $section[0],
            'label' => $section[1],
            'icon' => $section[2],
            'href' => route('account.show', $section[0] === 'profile' ? [] : ['tab' => $section[0]]),
            'active' => $tab === $section[0] || ($section[0] === 'security' && $onSecurityPage),
            'count' => null,
            'countLabel' => null,
        ], [
            ['profile', 'Profile', 'lucide:user-round'],
            ['security', 'Sign-in and security', 'lucide:lock-keyhole'],
            ['notifications', 'Notifications', 'lucide:bell'],
            ['connected', 'Connected apps', 'lucide:plug'],
            ['privacy', 'Privacy and data', 'lucide:shield'],
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function admin(User $user): array
    {
        if (! $user->isAdmin()) {
            return [];
        }

        $serverOrders = Server::awaitingApproval()->count();
        $waiting = SupportTicket::whereIn('status', SupportTicket::QUEUES['lifna'])->count();
        $requests = FeatureRequest::where('status', FeatureRequest::STATUS_NEW)->count();

        return [
            $this->item('admin', 'Overview', 'lucide:layout-dashboard', route('admin.dashboard'), ['admin.dashboard']),
            $this->item('admin-users', 'Accounts', 'lucide:users', route('admin.users'), ['admin.users*', 'admin.teams', 'admin.agencies', 'admin.interest*']),
            $this->item('admin-sites', 'Sites', 'lucide:globe', route('admin.sites'), ['admin.sites*']),
            $this->item('admin-servers', 'Servers', 'lucide:server', route('admin.servers'), ['admin.servers*'], $serverOrders, $serverOrders . ' server ' . str('order')->plural($serverOrders) . ' to approve'),
            $this->item('admin-queue', 'Queue', 'lucide:list-ordered', route('admin.queue'), ['admin.queue']),
            $this->item('admin-support', 'Support', 'lucide:life-buoy', route('admin.support.index'), ['admin.support.*'], $waiting, $waiting . ' ' . str('conversation')->plural($waiting) . ' waiting for Lifna'),
            $this->item('admin-feature-requests', 'Feature requests', 'lucide:lightbulb', route('admin.feature-requests.index'), ['admin.feature-requests.*'], $requests, $requests . ' feature ' . str('request')->plural($requests) . ' to review'),
            $this->item('admin-billing', 'Billing', 'lucide:banknote', route('admin.workspaces'), ['admin.workspaces*', 'admin.older-plans*', 'admin.revenue*', 'admin.billing-deals*', 'admin.discount-applications*']),
        ];
    }

    /**
     * @param  list<string>  $matches
     * @return array<string, mixed>
     */
    private function item(string $key, string $label, string $icon, string $href, array $matches, int $count = 0, ?string $countLabel = null): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'icon' => $icon,
            'href' => $href,
            'active' => $this->request->routeIs(...$matches),
            'count' => $count > 0 ? $count : null,
            'countLabel' => $count > 0 ? $countLabel : null,
        ];
    }
}
