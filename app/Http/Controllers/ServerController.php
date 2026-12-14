<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Server;
use App\Models\User;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Customers' own servers: machines they pay for directly that run only their sites. */
class ServerController extends Controller
{
    public function index(Request $request): View
    {
        $user = $this->user($request);

        return view('servers.index', [
            'servers' => Server::ownedBy($user)->where('status', '!=', 'revoked')->withCount('environments')->orderBy('name')->get(),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'agency' => $user->ownedAgency,
        ]);
    }

    public function store(Request $request, PodHostService $hosts): RedirectResponse
    {
        abort_unless((bool) config('lifna.pod.enabled'), 404);
        $user = $this->user($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'pool' => ['required', Rule::in(array_keys(Server::ROLES))],
            'owner' => ['required', Rule::in(['me', 'agency'])],
        ]);
        $agencyId = $data['owner'] === 'agency' ? $user->ownedAgency?->id : null;
        if ($data['owner'] === 'agency' && $agencyId === null) {
            return back()->withErrors(['owner' => 'Only an agency owner can add a server for the agency.']);
        }

        try {
            $connected = $hosts->connect($data['name'], $data['pool'], $agencyId, $agencyId === null ? $user->id : null);
        } catch (ServerProviderException $e) {
            return back()->withInput()->withErrors(['name' => $e->getMessage()]);
        }

        return to_route('servers.index')
            ->with('success', "Added {$connected['server']->name}. Run the command below as root on the server within " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes.')
            ->with('install_command', $connected['command']);
    }

    public function destroy(Request $request, Server $server, PodHostService $hosts): RedirectResponse
    {
        abort_unless($server->isOwnedBy($this->user($request)), 404);

        try {
            $hosts->destroy($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }

        return to_route('servers.index')->with('success', "{$server->name} is disconnected from Lifna. The machine keeps running until you shut it down.");
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
