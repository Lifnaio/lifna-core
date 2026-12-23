<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\Server;
use App\Models\ServerUsageSample;
use App\Models\Site;
use App\Models\User;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\ServerFeeCalculator;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\PodEnrolmentService;
use App\Services\ServerUsageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Customers' own servers: machines that run only their sites, ordered through Lifna or connected by them. */
class ServerController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->user($request);
        $servers = Server::ownedBy($user)->where('status', '!=', 'revoked')->withCount('environments')->orderBy('name')->get();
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
        ]);
    }

    public function create(Request $request, ServerCatalogue $catalogue): View
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);

        return view('servers.create', [
            ...$catalogue->orderForm(),
            'agency' => $this->user($request)->ownedAgency,
            'returnToSite' => $request->query('return_to') === 'sites.create',
            'suggestedNames' => ['shared' => Server::suggestName(Server::CUSTOMER_NAME, Server::ownedBy($this->user($request)))],
        ]);
    }

    public function store(Request $request, PodHostService $hosts, ServerCatalogue $catalogue): RedirectResponse
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);
        $user = $this->user($request);
        $data = $request->validate([
            'provider' => ['nullable', Rule::in(['manual', ...array_keys(ServerCatalogue::PROVIDERS)])],
            'pool' => ['nullable', Rule::in(array_keys(Server::ROLES))],
            'owner' => ['nullable', Rule::in(['me', 'agency'])],
            'server_type' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:30'],
            'return_to' => ['nullable', Rule::in(['sites.create'])],
        ]);
        $data['name'] = Server::suggestName(Server::CUSTOMER_NAME, Server::ownedBy($user));
        $provider = $data['provider'] ?? 'manual';
        $redirect = to_route('servers.index')->with('return_to_site', ($data['return_to'] ?? null) === 'sites.create');

        if ($provider !== 'manual') {
            try {
                $price = $catalogue->quote($provider, (string) ($data['server_type'] ?? ''), (string) ($data['location'] ?? ''));
                $cost = $catalogue->providerCost($provider, (string) ($data['server_type'] ?? ''), (string) ($data['location'] ?? ''));
            } catch (ServerProviderException $e) {
                return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
            }
            if ($price === null) {
                return back()->withInput()->withErrors(['server_type' => 'That size isn\'t offered in this region. Pick another.']);
            }
            $server = $hosts->order($provider, $data['name'], (string) $data['server_type'], (string) $data['location'], $price, $user->id, providerCost: $cost);

            return $redirect->with('success', "Ordered {$server->name}. Lifna creates it once the order is confirmed, and it shows Online here when it's ready for sites.");
        }

        $agencyId = ($data['owner'] ?? 'me') === 'agency' ? $user->ownedAgency?->id : null;
        if (($data['owner'] ?? 'me') === 'agency' && $agencyId === null) {
            return back()->withErrors(['owner' => 'Only an agency owner can add a server for the agency.']);
        }

        if (DemoMode::enabled()) {
            // No enrolment token in a demo: a real machine must never join it. The agent's arrival is simulated.
            $server = app(PodEnrolmentService::class)->register($data['name'], $data['pool'] ?? 'shared', $agencyId);
            $server->forceFill([
                'user_id' => $agencyId === null ? $user->id : null, 'status' => 'active', 'pod_version' => 'demo', 'last_heartbeat_at' => now(),
                'public_ipv4' => '203.0.113.' . random_int(30, 250), 'capabilities' => DemoSeeder::CAPABILITIES,
                'capacity' => ['cpu_cores' => 2, 'memory_bytes' => 4 * 1024 ** 3, 'memory_used_bytes' => 1024 ** 3, 'disk_bytes' => 80 * 1024 ** 3, 'disk_used_bytes' => 9 * 1024 ** 3],
            ])->save();

            return $redirect->with('success', "Added {$server->name}. In this demo it connects straight away; on a real install you run a one-line command on the server first.");
        }

        try {
            $connected = $hosts->connect($data['name'], $data['pool'] ?? 'shared', $agencyId, $agencyId === null ? $user->id : null);
        } catch (ServerProviderException $e) {
            return back()->withInput()->withErrors(['name' => $e->getMessage()]);
        }

        return $redirect
            ->with('success', "Added {$connected['server']->name}. Run the command below as root on the server within " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes.')
            ->with('install_command', $connected['command']);
    }

    /** One server: how it is doing, how full it is, then the sites and environments it runs. */
    public function show(Request $request, Server $server, ServerUsageService $usage): View
    {
        abort_unless($server->isOwnedBy($this->user($request)) && ! $server->isRevoked(), 404);

        $environments = Environment::query()
            ->where('server_id', $server->id)
            ->where('type', '!=', 'update')
            ->with('site')
            ->orderBy('name')
            ->get();

        $siteNames = Site::query()->whereIn('id', $environments->pluck('site_id')->unique())->pluck('name', 'id');

        return view('servers.show', [
            'server' => $server,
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
        ]);
    }

    public function size(Request $request, Server $server, ServerResizeService $resizes, ServerUsageService $usage, ServerFeeCalculator $fees): View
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
            'usage' => $usage->summary($server),
            'pressure' => $usage->pressure($server),
            'coverPricePence' => $server->user !== null ? $fees->coverAddon($server->cover_partner_cost_pence ?? (int) FeeTerms::number('cover_partner_cost_pence'), FeeTerms::for($server->user)) : null,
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

        $server->update(['cover_enabled' => (bool) $data['cover_enabled']]);

        return to_route('servers.size', $server)->with('success', $server->cover_enabled
            ? "24/7 cover is on for {$server->name}, billed from today."
            : "24/7 cover is off for {$server->name}. You're billed for it up to today.");
    }

    public function destroy(Request $request, Server $server, PodHostService $hosts): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)), 404);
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

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
