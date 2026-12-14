<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\Infrastructure\HetznerCloudProvider;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminServerController extends Controller
{
    public function index(HetznerCloudProvider $hetzner): View
    {
        $servers = Server::where('provider', '!=', 'local')
            ->where('status', '!=', 'revoked')
            ->withCount('environments')
            ->orderBy('name')
            ->get();

        $catalogue = null;
        $catalogueError = null;
        if ($hetzner->configured()) {
            try {
                $catalogue = $hetzner->catalogue();
            } catch (ServerProviderException $e) {
                $catalogueError = $e->getMessage();
            }
        }

        return view('admin.servers.index', [
            'servers' => $servers,
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'hetznerConfigured' => $hetzner->configured(),
            'catalogue' => $catalogue,
            'catalogueError' => $catalogueError,
            'defaults' => [
                'server_type' => config()->string('lifna.hetzner.default_server_type'),
                'location' => config()->string('lifna.hetzner.default_location'),
            ],
        ]);
    }

    public function store(Request $request, PodHostService $hosts, HetznerCloudProvider $hetzner): RedirectResponse
    {
        if (! config('lifna.pod.enabled')) {
            return back()->withErrors(['provider' => 'Turn on Pods (LIFNA_POD_ENABLED) before adding one.']);
        }

        $rules = [
            'name' => ['required', 'string', 'max:60'],
            'provider' => ['required', Rule::in(['hetzner', 'manual'])],
            'pool' => ['required', Rule::in(array_keys(Server::ROLES))],
        ];
        if ($request->input('provider') === 'hetzner') {
            try {
                $catalogue = $hetzner->catalogue();
            } catch (ServerProviderException $e) {
                return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
            }
            $rules['server_type'] = ['required', Rule::in(array_column($catalogue['server_types'], 'name'))];
            $rules['location'] = ['required', Rule::in(array_column($catalogue['locations'], 'name'))];
        }
        $data = $request->validate($rules);

        try {
            if ($data['provider'] === 'manual') {
                $connected = $hosts->connect($data['name'], $data['pool']);

                return to_route('admin.servers')
                    ->with('success', "Registered {$connected['server']->name}. Run this command as root on the server within the next " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes.')
                    ->with('install_command', $connected['command']);
            }

            $server = $hosts->create('hetzner', $data['name'], $data['pool'], null, [
                'server_type' => $data['server_type'],
                'location' => $data['location'],
            ]);
        } catch (ServerProviderException $e) {
            return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
        }

        return to_route('admin.servers')->with('success', "Creating {$server->name}. It installs the agent and joins Lifna by itself, usually within a few minutes.");
    }

    public function destroy(Server $server, PodHostService $hosts): RedirectResponse
    {
        try {
            $hosts->destroy($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }

        return to_route('admin.servers')->with('success', "{$server->name} was removed" . ($server->provider === 'manual' ? '. Its agent is disconnected; the machine itself is yours to shut down.' : ' and deleted at the provider.'));
    }
}
