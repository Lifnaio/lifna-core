<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SizeScheduleStatus;
use App\Enums\WorkspaceBillingState;
use App\Exceptions\ServerTransferException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServerSizeSchedule;
use App\Models\ServerUsageSample;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Rules\TypedName;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\ServerFeeCalculator;
use App\Services\Billing\ServerMonthlyPrice;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\CurrentTeam;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerInsights;
use App\Services\Infrastructure\ServerOrderService;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\Infrastructure\ServerSizeGuide;
use App\Services\Infrastructure\ServerSizeScheduleService;
use App\Services\Infrastructure\ServerStack;
use App\Services\PodEnrolmentService;
use App\Services\ServerTransferService;
use App\Services\ServerUsageService;
use App\Services\SiteOverview;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Customers' own servers: machines that run only their sites, ordered through Lifna or connected by them. */
class ServerController extends Controller
{
    public function __construct(private readonly CurrentTeam $currentTeam, private readonly WorkspaceBilling $billing, private readonly ServerMonthlyPrice $prices) {}

    public function index(Request $request, ServerTransferService $transfers): View
    {
        $user = $this->user($request);
        $workspace = $this->currentTeam->workspace($user);
        $byWorkspace = $this->billing->state($workspace) !== WorkspaceBillingState::NotApplied;
        $servers = ($byWorkspace ? $workspace->servers()->getQuery() : Server::ownedBy($user))
            ->where('status', '!=', 'revoked')->withCount([
                'environments' => fn ($query) => $query->where('type', '!=', 'update'),
                'environments as update_copies_count' => fn ($query) => $query->where('type', 'update'),
            ])->orderBy('name')->get();
        $serverIds = $servers->pluck('id');

        $siteCounts = Environment::query()
            ->whereIn('server_id', $serverIds)
            ->where('type', '!=', 'update')
            ->selectRaw('server_id, count(distinct site_id) as sites')
            ->groupBy('server_id')
            ->pluck('sites', 'server_id');

        $latestCpu = ServerUsageSample::query()
            ->whereIn('server_id', $serverIds)
            ->where('recorded_at', '>=', now()->subHour())
            ->orderBy('recorded_at')
            ->get()
            ->keyBy('server_id')
            ->map(fn (ServerUsageSample $sample): int => $sample->cpu_percent);

        $agencyId = $user->ownedAgency?->id;
        $sharedSites = Site::query()
            ->where(fn ($q) => $q->where('user_id', $user->id)->when($agencyId !== null, fn ($inner) => $inner->orWhere('agency_id', $agencyId)))
            ->where('hosting', '!=', 'dedicated')
            // Pooled sites whose server now belongs to this account are already counted in the table above.
            ->whereDoesntHave('environments', fn ($q) => $q->whereIn('server_id', $servers->pluck('id')))
            ->count();

        return view('servers.index', [
            'servers' => $servers,
            'siteCounts' => $siteCounts,
            'latestCpu' => $latestCpu,
            'sharedSites' => $sharedSites,
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'allowance' => $byWorkspace ? ['used' => $this->billing->serversUsed($workspace), 'limit' => $this->billing->serverLimit($workspace)] : null,
            'canGive' => $servers->filter(fn (Server $server): bool => $transfers->canGive($server, $user))->modelKeys(),
            'canManage' => ! $byWorkspace || $workspace->roleOf($user)?->canManageMembers() === true,
            'movable' => $byWorkspace && $workspace->team instanceof Team ? $this->movableTo($workspace->team, $user) : new Collection,
            'team' => $workspace->team,
            'prices' => $servers->mapWithKeys(fn (Server $server): array => [$server->id => $this->prices->pence($server)])->all(),
        ]);
    }

    public function create(Request $request, ServerCatalogue $catalogue, PlanCatalogue $plans, WorkspaceOverview $overview, ServerSizeGuide $guide): View|RedirectResponse
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);
        $user = $this->user($request);
        $workspace = $this->newServerWorkspace($user);
        if ($workspace instanceof Workspace && $this->billing->newServerRefusal($workspace) !== null) {
            if ($this->billing->state($workspace) === WorkspaceBillingState::NoPlan) {
                return to_route('workspace.setup');
            }
            $used = $this->billing->serversUsed($workspace);

            return view('servers.allowance', [
                ...$overview->for($workspace),
                'reason' => $this->billing->newServerRefusal($workspace),
                'larger' => $workspace->approved_servers === null ? $plans->recommendedFor($used + 1) : null,
                'roomiest' => $this->roomiest($workspace),
            ]);
        }

        $form = $catalogue->orderForm(FeeTerms::forWorkspace($workspace ?? $this->currentTeam->workspace($user)), forCustomer: true);

        return view('servers.create', [
            'allowConnect' => $catalogue->customersMayConnect(),
            ...$form,
            'profiles' => $guide->profiles(),
            'recommendations' => array_map($guide->recommendations(...), $form['options']),
            'planCoversManagement' => $workspace instanceof Workspace && ! config()->boolean('lifna.plans.management_fee', false),
            'onTrial' => $workspace instanceof Workspace && $this->billing->state($workspace) === WorkspaceBillingState::Trial,
            'agency' => $this->user($request)->ownedAgency,
            'returnToSite' => $request->query('return_to') === 'sites.create',
            'suggestedNames' => ['shared' => Server::suggestName(Server::CUSTOMER_NAME, Server::ownedBy($this->user($request)))],
        ]);
    }

    public function store(Request $request, PodHostService $hosts, ServerCatalogue $catalogue, ServerOrderService $orders): RedirectResponse
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);
        $user = $this->user($request);
        $workspace = $this->newServerWorkspace($user);
        $terms = FeeTerms::forWorkspace($workspace ?? $this->currentTeam->workspace($user));
        $data = $request->validate([
            'provider' => [$catalogue->customersMayConnect() ? 'nullable' : 'required', Rule::in($catalogue->customerChoices())],
            'pool' => ['nullable', Rule::in(array_keys(Server::ROLES))],
            'owner' => ['nullable', Rule::in(['me', 'agency'])],
            'server_type' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:30'],
            'return_to' => ['nullable', Rule::in(['sites.create'])],
        ], ['provider' => 'New servers can only be created at ' . implode(' or ', array_column($catalogue->customerProviders(), 'label')) . '.']);
        $data['name'] = Server::suggestName(Server::CUSTOMER_NAME, $workspace instanceof Workspace ? $workspace->servers()->getQuery() : Server::ownedBy($user));
        $provider = $data['provider'] ?? 'manual';
        $redirect = to_route('servers.index')->with('return_to_site', ($data['return_to'] ?? null) === 'sites.create');

        if ($provider !== 'manual') {
            try {
                $price = $catalogue->quote($provider, (string) ($data['server_type'] ?? ''), (string) ($data['location'] ?? ''), $terms);
                $cost = $catalogue->providerCost($provider, (string) ($data['server_type'] ?? ''), (string) ($data['location'] ?? ''));
            } catch (ServerProviderException $e) {
                return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
            }
            if ($price === null) {
                return back()->withInput()->withErrors(['server_type' => 'That size isn\'t offered in this region. Pick another.']);
            }
            $server = $hosts->order($provider, $data['name'], (string) $data['server_type'], (string) $data['location'], $price, $user->id, providerCost: $cost, workspaceId: $workspace?->id);

            if ($orders->placed($server, $workspace)) {
                return $redirect->with('success', "Creating {$server->name}. It shows Online here in a few minutes, when it's ready for sites.");
            }

            return $redirect->with('success', "Ordered {$server->name}. Lifna creates it once the order is confirmed, and it shows Online here when it's ready for sites.");
        }

        $agencyId = ($data['owner'] ?? 'me') === 'agency' ? $user->ownedAgency?->id : null;
        if (($data['owner'] ?? 'me') === 'agency' && $agencyId === null) {
            return back()->withErrors(['owner' => 'Only an agency owner can add a server for the agency.']);
        }

        if (DemoMode::enabled()) {
            // No enrolment token in a demo: a real machine must never join it. The agent's arrival is simulated.
            $server = app(PodEnrolmentService::class)->register($data['name'], $data['pool'] ?? 'shared', $agencyId, userId: $agencyId === null ? $user->id : null, workspaceId: $workspace?->id);
            $server->forceFill([
                'status' => 'active', 'pod_version' => 'demo', 'last_heartbeat_at' => now(),
                'public_ipv4' => '203.0.113.' . random_int(30, 250), 'capabilities' => DemoSeeder::CAPABILITIES,
                'capacity' => ['cpu_cores' => 2, 'memory_bytes' => 4 * 1024 ** 3, 'memory_used_bytes' => 1024 ** 3, 'disk_bytes' => 80 * 1024 ** 3, 'disk_used_bytes' => 9 * 1024 ** 3],
            ])->save();

            return $redirect->with('success', "Added {$server->name}. In this demo it connects straight away; on a real install you run a one-line command on the server first.");
        }

        try {
            $connected = $hosts->connect($data['name'], $data['pool'] ?? 'shared', $agencyId, $agencyId === null ? $user->id : null, $workspace?->id);
        } catch (ServerProviderException $e) {
            return back()->withInput()->withErrors(['name' => $e->getMessage()]);
        }

        return $redirect
            ->with('success', "Added {$connected['server']->name}. Run the command below as root on the server within " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes.')
            ->with('install_command', $connected['command']);
    }

    /** One server: how it is doing, how full it is, then the sites and environments it runs. */
    public function show(Request $request, Server $server, ServerUsageService $usage, ServerTransferService $transfers, ServerInsights $insights, ServerStack $stack, SiteOverview $siteOverview): View
    {
        abort_unless($server->isVisibleTo($this->user($request)) && ! $server->isRevoked(), 404);

        $environments = Environment::query()
            ->where('server_id', $server->id)
            ->where('type', '!=', 'update')
            ->with('site')
            ->orderBy('name')
            ->get();

        $siteNames = Site::query()->whereIn('id', $environments->pluck('site_id')->unique())->pluck('name', 'id');

        return view('servers.show', [
            'canManage' => $server->isOwnedBy($this->user($request)),
            'canGive' => $transfers->canGive($server, $this->user($request)),
            'server' => $server,
            'pricePence' => $this->prices->pence($server),
            'siteOverview' => $siteOverview,
            'nextSpell' => $server->sizeSchedules()->open()->orderBy('starts_at')->first(),
            'updatePreviews' => Environment::query()->where('server_id', $server->id)->where('type', 'update')->count(),
            'sites' => $environments->groupBy('site_id')->sortBy(function ($group, int|string $siteId) use ($siteNames): string {
                $name = $siteNames->get($siteId);

                return is_string($name) ? $name : '';
            }),
            'meters' => array_filter([
                'Memory' => $server->usagePercent('memory'),
                'Disk' => $server->usagePercent('disk'),
            ], fn (?int $percent): bool => $percent !== null),
            'usage' => $usage->summary($server),
            'pressure' => $usage->pressure($server),
            'provider' => $details = $insights->details($server),
            'backups' => $insights->backupStatus($server, $details),
            'stack' => $stack->for($server, $environments, $details['os'] ?? null),
        ]);
    }

    /** The resource and network graphs, loaded after the page because the network figures come from the provider. */
    public function usage(Request $request, Server $server, ServerUsageService $usage, ServerInsights $insights): View
    {
        abort_unless($server->isVisibleTo($this->user($request)) && ! $server->isRevoked(), 404);
        $range = $request->string('range')->toString();
        $range = array_key_exists($range, ServerUsageService::RANGES) ? $range : '24h';

        return view('servers._usage', [
            'server' => $server,
            'range' => $range,
            'points' => $usage->history($server, $range),
            'network' => $insights->network($server, $range),
        ]);
    }

    public function size(Request $request, Server $server, ServerResizeService $resizes, ServerSizeScheduleService $schedules, ServerUsageService $usage, ServerFeeCalculator $fees): View
    {
        abort_unless($server->isOwnedBy($this->user($request)) && in_array($server->provider, array_keys(ServerCatalogue::PROVIDERS), true), 404);

        try {
            $sizes = $resizes->sizes($server);
            $error = null;
        } catch (ServerProviderException $e) {
            $sizes = [];
            $error = $e->getMessage();
        }

        return view('servers.size', [
            'server' => $server,
            'sizes' => $sizes,
            'catalogueError' => $error,
            'growsDisk' => collect($sizes)->contains(fn (array $size): bool => $size['grows_disk'] ?? false),
            'biggerSizes' => $schedules->biggerSizes($sizes),
            'schedules' => $server->sizeSchedules()
                ->where(fn ($query) => $query->open()->orWhere('updated_at', '>=', now()->subDays(14)))
                ->orderByDesc('starts_at')->limit(20)->get()
                ->sortBy(fn (ServerSizeSchedule $schedule): array => in_array($schedule->status, SizeScheduleStatus::open(), true) ? [0, $schedule->starts_at->getTimestamp()] : [1, -$schedule->starts_at->getTimestamp()])->values(),
            'startsBilling' => $server->user_id !== null && $server->monthly_cost_minor === null,
            'chargesManagement' => $fees->managementFee(10000, FeeTerms::forWorkspace($server->workspace))['fee_pence'] > 0,
            'usage' => $usage->summary($server),
            'pressure' => $usage->pressure($server),
            'coverOffered' => FeeTerms::coverOffered(),
            'coverPricePence' => $server->user !== null && (FeeTerms::coverOffered() || $server->cover_enabled) ? $fees->coverAddon($server->cover_partner_cost_pence ?? (int) FeeTerms::number('cover_partner_cost_pence'), FeeTerms::for($server->user)) : null,
        ]);
    }

    public function resize(Request $request, Server $server, ServerResizeService $resizes): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)), 404);
        $data = $request->validate(['server_type' => ['required', 'string', 'max:30']]);

        try {
            $resizes->request($server, $data['server_type']);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server_type' => $e->getMessage()]);
        }

        return to_route('servers.size', $server)
            ->with('success', "Resizing {$server->name} to {$data['server_type']}. Its sites are offline for a few minutes while it restarts.");
    }

    public function autoscale(Request $request, Server $server, ServerResizeService $resizes): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)), 404);
        $data = $request->validate([
            'autoscale_enabled' => ['boolean'],
            'autoscale_max_server_type' => ['nullable', 'string', 'max:30'],
            'autoscale_window_hour' => ['required', 'integer', 'between:0,23'],
        ]);
        $max = $data['autoscale_max_server_type'] ?? null;
        if ($max !== null) {
            try {
                $known = collect($resizes->sizes($server))->contains('name', $max);
            } catch (ServerProviderException $e) {
                return back()->withErrors(['autoscale_max_server_type' => $e->getMessage()]);
            }
            if (! $known) {
                return back()->withErrors(['autoscale_max_server_type' => 'Pick one of the sizes listed.']);
            }
        }

        $server->update([
            'autoscale_enabled' => (bool) ($data['autoscale_enabled'] ?? false),
            'autoscale_max_server_type' => $max,
            'autoscale_window_hour' => (int) $data['autoscale_window_hour'],
        ]);

        return to_route('servers.size', $server)
            ->with('success', $server->autoscale_enabled ? 'Auto resize is on.' : 'Auto resize is off.');
    }

    public function cover(Request $request, Server $server): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)) && $server->user_id !== null, 404);
        $data = $request->validate(['cover_enabled' => ['required', 'boolean']]);

        $offered = FeeTerms::coverOffered();
        if ($data['cover_enabled'] && ! $offered) {
            return to_route('servers.size', $server)->with('error', "Lifna doesn't offer 24/7 cover, so nothing has changed.");
        }

        $server->update(['cover_enabled' => (bool) $data['cover_enabled']]);

        return to_route('servers.size', $server)->with('success', match (true) {
            $server->cover_enabled => "24/7 cover is on for {$server->name}, billed from today.",
            $offered => "24/7 cover is off for {$server->name}. You're billed for it up to today.",
            default => "24/7 cover is off for {$server->name}.",
        });
    }

    public function destroy(Request $request, Server $server, PodHostService $hosts): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)), 404);
        if ($server->isDeletedWithProvider()) {
            $request->validate(['confirm_name' => [new TypedName($server->name)]]);
        }
        $wasOrder = $server->isAwaitingApproval();

        try {
            $hosts->destroy($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }

        $message = match (true) {
            $wasOrder => "Cancelled the order for {$server->name}.",
            $server->provider === 'manual' => "{$server->name} is disconnected from Lifna. The machine keeps running until you shut it down.",
            default => "{$server->name} is deleted and its billing stops.",
        };

        return to_route('servers.index')->with('success', $message);
    }

    /** What the customer pays their own provider, so their totals can include it. Lifna never charges it. */
    public function ownCost(Request $request, Server $server): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)) && $server->provider === 'manual', 404);
        $data = $request->validate(['own_cost' => ['nullable', 'numeric', 'between:0,100000']], [], ['own_cost' => 'monthly cost']);
        $server->update(['own_cost_pence' => isset($data['own_cost']) ? (int) round((float) $data['own_cost'] * 100) : null]);

        return to_route('workspace.infrastructure')->with('success', "Saved what {$server->name} costs you.");
    }

    /** Hands a personal server to the current team, so its plan covers it and its members can use it. */
    public function moveToTeam(Request $request, Server $server, ServerTransferService $transfers): RedirectResponse
    {
        $user = $this->user($request);
        $team = $this->currentTeam->for($user);
        abort_unless($team instanceof Team && $team->roleOf($user)?->canManageMembers() === true && $this->movableTo($team, $user)->contains($server), 404);
        try {
            $transfers->move($server, $user, Workspace::forTeam($team));
        } catch (ServerTransferException $e) {
            return back()->with('error', $e->getMessage());
        }

        return to_route('servers.index')->with('success', "{$server->name} now belongs to {$team->name}. Everyone in the team can put sites on it.");
    }

    /**
     * The person's own servers that run nothing but this team's sites.
     *
     * @return Collection<int, Server>
     */
    private function movableTo(Team $team, User $user): Collection
    {
        return Server::query()->where('user_id', $user->id)->where('status', '!=', 'revoked')
            ->where('workspace_id', Workspace::forUser($user)->id)
            ->whereHas('environments', fn ($query) => $query->whereHas('site', fn ($site) => $site->where('team_id', $team->id)))
            ->whereDoesntHave('environments', fn ($query) => $query->whereHas('site', fn ($site) => $site->whereNull('team_id')->orWhere('team_id', '!=', $team->id)))
            ->orderBy('name')->get();
    }

    /** The workspace a new server joins, or null while workspace plans don't apply and servers belong to a person. */
    private function newServerWorkspace(User $user): ?Workspace
    {
        $workspace = $this->currentTeam->workspace($user);
        if ($this->billing->state($workspace) === WorkspaceBillingState::NotApplied) {
            return null;
        }
        abort_unless($workspace->roleOf($user)?->canManageMembers() === true, 403, 'Only owners and admins can add servers to this team.');

        return $workspace;
    }

    /** The online server with the most free memory, to suggest instead of adding another. */
    private function roomiest(Workspace $workspace): ?Server
    {
        return $workspace->servers()->where('status', 'active')->get()
            ->filter(fn (Server $server): bool => $server->takesLiveSites() && $server->canHostNewSites() && $server->usagePercent('memory') !== null)
            ->sortBy(fn (Server $server): int => $server->usagePercent('memory') ?? 100)->first();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
