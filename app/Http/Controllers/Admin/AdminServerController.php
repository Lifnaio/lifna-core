<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\Infrastructure\PlatformSshKeyService;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminServerController extends Controller
{
    public function index(PodHostService $hosts, PlatformSshKeyService $keys): View
    {
        $servers = Server::where('provider', '!=', 'local')
            ->where('status', '!=', 'revoked')
            ->with(['user', 'agency'])
            ->withCount('environments')
            ->orderBy('name')
            ->get()
            ->each(fn (Server $server) => $hosts->refreshAddresses($server));

        return view('admin.servers.index', [
            'shared' => $servers->reject(fn (Server $server): bool => $server->isCustomerOwned()),
            'orders' => $servers->filter(fn (Server $server): bool => $server->isAwaitingApproval())->sortBy('ordered_at'),
            'dedicated' => $servers->filter(fn (Server $server): bool => $server->isCustomerOwned() && ! $server->isAwaitingApproval()),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'sshKey' => $keys->current(),
        ]);
    }

    public function create(ServerCatalogue $catalogue): View
    {
        return view('admin.servers.create', [
            ...$catalogue->orderForm(),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'suggestedNames' => $this->suggestedNames(),
        ]);
    }

    /** @return array<string, string> */
    private function suggestedNames(): array
    {
        $lifnaOwned = fn () => Server::query()->whereNull('user_id')->whereNull('agency_id');

        return array_map(fn (string $prefix): string => Server::suggestName($prefix, $lifnaOwned()), Server::ROLE_NAMES);
    }

    /** Lifna's own key for getting in to a server when the agent can't help; every download is logged. */
    public function sshKey(Request $request, PlatformSshKeyService $keys): Response
    {
        $key = $keys->current();
        Log::warning('Lifna SSH private key downloaded', ['user_id' => $request->user()?->getKey(), 'fingerprint' => $key->fingerprint_sha256]);

        return response($key->getPrivateKeyDecrypted(), 200, [
            'Content-Type' => 'application/x-pem-file',
            'Content-Disposition' => 'attachment; filename="lifna-cloud_ed25519"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function approve(Server $server, PodHostService $hosts): RedirectResponse
    {
        try {
            $hosts->approve($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }

        return to_route('admin.servers')->with('success', "Creating {$server->name} at " . $server->providerLabel() . '. It joins Lifna by itself, usually within a few minutes.');
    }

    public function store(Request $request, PodHostService $hosts, ServerCatalogue $catalogue): RedirectResponse
    {
        if (! config('lifna.pod.enabled')) {
            return back()->withErrors(['provider' => 'Turn on Pods (LIFNA_POD_ENABLED) before adding one.']);
        }

        $rules = [
            'name' => ['nullable', 'string', 'max:60'],
            'provider' => ['required', Rule::in(['manual', ...array_keys(ServerCatalogue::PROVIDERS)])],
            'pool' => ['required', Rule::in(array_keys(Server::ROLES))],
        ];
        $provider = $request->string('provider')->toString();
        if (array_key_exists($provider, ServerCatalogue::PROVIDERS)) {
            try {
                $offer = $catalogue->driver($provider)->catalogue();
            } catch (ServerProviderException $e) {
                return back()->withInput()->withErrors(['provider' => $e->getMessage()]);
            }
            $rules['server_type'] = ['required', Rule::in(array_column($offer['server_types'], 'name'))];
            $rules['location'] = ['required', Rule::in(array_column($offer['locations'], 'name'))];
        }
        $data = $request->validate($rules);
        $data['name'] = trim((string) ($data['name'] ?? '')) ?: $this->suggestedNames()[$data['pool']];

        try {
            if ($data['provider'] === 'manual') {
                $connected = $hosts->connect($data['name'], $data['pool']);

                return to_route('admin.servers')
                    ->with('success', "Registered {$connected['server']->name}. Run this command as root on the server within the next " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes.')
                    ->with('install_command', $connected['command']);
            }

            $server = $hosts->create($data['provider'], $data['name'], $data['pool'], null, [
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
        $wasOrder = $server->isAwaitingApproval();
        try {
            $hosts->destroy($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }

        $message = match (true) {
            $wasOrder => "Declined the order for {$server->name}. Nothing was created at the provider.",
            $server->provider === 'manual' => "{$server->name} was removed. Its agent is disconnected; the machine itself is yours to shut down.",
            default => "{$server->name} was removed and deleted at the provider.",
        };

        return to_route('admin.servers')->with('success', $message);
    }
}
