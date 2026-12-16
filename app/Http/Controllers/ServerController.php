<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\User;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\Infrastructure\ServerResizeService;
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

        return view('servers.index', [
            'servers' => Server::ownedBy($user)->where('status', '!=', 'revoked')->withCount('environments')->orderBy('name')->get(),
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
            'suggestedNames' => ['shared' => Server::suggestName('Server', Server::ownedBy($this->user($request)))],
        ]);
    }

    public function store(Request $request, PodHostService $hosts, ServerCatalogue $catalogue): RedirectResponse
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);
        $user = $this->user($request);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'provider' => ['nullable', Rule::in(['manual', ...array_keys(ServerCatalogue::PROVIDERS)])],
            'pool' => ['nullable', Rule::in(array_keys(Server::ROLES))],
            'owner' => ['nullable', Rule::in(['me', 'agency'])],
            'server_type' => ['nullable', 'string', 'max:30'],
            'location' => ['nullable', 'string', 'max:30'],
            'return_to' => ['nullable', Rule::in(['sites.create'])],
        ]);
        $data['name'] = trim((string) ($data['name'] ?? '')) ?: Server::suggestName('Server', Server::ownedBy($user));
        $provider = $data['provider'] ?? 'manual';
        $redirect = to_route('servers.index')->with('return_to_site', ($data['return_to'] ?? null) === 'sites.create');

        if ($provider !== 'manual') {
            try {
                $price = $catalogue->quote($provider, (string) ($data['server_type'] ?? ''), (string) ($data['location'] ?? ''));
            } catch (ServerProviderException $e) {
                return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
            }
            if ($price === null) {
                return back()->withInput()->withErrors(['server_type' => 'That size isn\'t offered in this region. Pick another.']);
            }
            $server = $hosts->order($provider, $data['name'], (string) $data['server_type'], (string) $data['location'], $price, $user->id);

            return $redirect->with('success', "Ordered {$server->name}. Lifna creates it once the order is confirmed, and it shows Active here when it's ready for sites.");
        }

        $agencyId = ($data['owner'] ?? 'me') === 'agency' ? $user->ownedAgency?->id : null;
        if (($data['owner'] ?? 'me') === 'agency' && $agencyId === null) {
            return back()->withErrors(['owner' => 'Only an agency owner can add a server for the agency.']);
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

    public function size(Request $request, Server $server, ServerResizeService $resizes, ServerUsageService $usage): View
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
