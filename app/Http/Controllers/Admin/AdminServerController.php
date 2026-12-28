<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ReenrolPodOverSshJob;
use App\Models\OperatorSshKey;
use App\Models\Server;
use App\Models\User;
use App\Rules\TypedName;
use App\Services\Infrastructure\PlatformSshKeyService;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\PodSshReenrolment;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use App\Services\PodAgentProgress;
use App\Services\PodAgentUpgradeService;
use App\Services\RunnerRolloutService;
use App\Services\ServerUsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminServerController extends Controller
{
    public function index(PodHostService $hosts, PlatformSshKeyService $keys, PodAgentUpgradeService $upgrades, PodSshReenrolment $reenrolment, PodAgentProgress $progress, RunnerRolloutService $rollouts): View
    {
        $servers = Server::where('provider', '!=', 'local')
            ->where('status', '!=', 'revoked')
            ->with(['user', 'agency'])
            ->withCount('environments')
            ->orderBy('name')
            ->get()
            ->each(fn (Server $server) => $hosts->refreshAddresses($server));

        $agentTarget = $servers->isEmpty() ? null : $upgrades->targetVersion();

        return view('admin.servers.index', [
            'shared' => $servers->reject(fn (Server $server): bool => $server->isCustomerOwned()),
            'orders' => $servers->filter(fn (Server $server): bool => $server->isAwaitingApproval())->sortBy('ordered_at'),
            'dedicated' => $servers->filter(fn (Server $server): bool => $server->isCustomerOwned() && ! $server->isAwaitingApproval()),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'setupProblems' => config('lifna.pod.enabled') ? array_values(array_filter([...$hosts->setupProblems(), $servers->isEmpty() ? null : $upgrades->pinWarning()])) : [],
            'agentTarget' => $agentTarget,
            'upgrading' => $upgrades->inFlight(),
            'progress' => $progress->forServers($servers, $agentTarget),
            'sshReenrol' => $reenrolment,
            'upgradeFailures' => $agentTarget === null ? collect() : $servers
                ->mapWithKeys(fn (Server $server): array => [$server->id => $upgrades->isBehind($server, $agentTarget) ? $upgrades->lastJobFailure($server, $agentTarget) : null])
                ->filter(),
            // Agents before automatic upgrades only move to a new release when the installer runs again.
            'needsReenrol' => $agentTarget === null ? collect() : $servers
                ->filter(fn (Server $server): bool => $upgrades->isBehind($server, $agentTarget) && ! $server->hasCapabilities([PodAgentUpgradeService::CAPABILITY]))
                ->keyBy('id'),
            'sshKey' => $keys->current(),
            'operatorKeys' => OperatorSshKey::with('addedBy')->orderBy('name')->get(),
            'rollout' => [
                'enabled' => config()->boolean('lifna.docker.runner_auto_rollout'),
                'at' => config()->string('lifna.docker.runner_rollout_at', '03:30'),
                'requested' => $rollouts->pendingRequest(),
                'running' => $rollouts->isRunning(),
                'last' => $rollouts->lastResult(),
            ],
        ]);
    }

    /** Re-rendered progress for each Pod whose agent is being updated, polled while any is. */
    public function progress(PodAgentUpgradeService $upgrades, PodAgentProgress $progress): JsonResponse
    {
        $servers = Server::where('provider', '!=', 'local')->where('status', '!=', 'revoked')->get();
        $target = $servers->isEmpty() ? null : $upgrades->targetVersion();

        return response()->json([
            'servers' => $progress->forServers($servers, $target)
                ->mapWithKeys(fn (array $item, int $id): array => [
                    (string) $servers->find($id)?->slug => view('admin.servers._agent-progress', ['progress' => $item])->render(),
                ]),
        ]);
    }

    public function usage(Request $request, Server $server, ServerUsageService $usage): View
    {
        $range = array_key_exists($request->string('range')->toString(), ServerUsageService::RANGES) ? $request->string('range')->toString() : '24h';

        return view('servers._usage', [
            'server' => $server,
            'range' => $range,
            'points' => $usage->history($server, $range),
            'network' => null,
        ]);
    }

    public function storeSshKey(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key_name' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/'],
            'public_key' => ['required', 'string', 'max:8000'],
        ], ['key_name.regex' => 'Use letters, numbers, dots, dashes or underscores.']);
        $publicKey = trim((string) $data['public_key']);
        $fingerprint = OperatorSshKey::fingerprintOf($publicKey);
        if ($fingerprint === null) {
            return back()->withInput()->withErrors(['public_key' => 'Paste a public key: one line starting with ssh-ed25519, ssh-rsa or ecdsa-sha2. Never the private key.']);
        }
        if (OperatorSshKey::where('fingerprint_md5', $fingerprint)->exists()) {
            return back()->withInput()->withErrors(['public_key' => 'That key is already added.']);
        }

        OperatorSshKey::create(['name' => $data['key_name'], 'public_key' => $publicKey, 'fingerprint_md5' => $fingerprint, 'added_by' => $request->user()?->getKey()]);
        Log::info('Operator SSH key added', ['user_id' => $request->user()?->getKey(), 'fingerprint' => $fingerprint]);

        return to_route('admin.servers')->with('success', "Added {$data['key_name']}. Servers Lifna creates from now on accept it; existing ones keep the keys they were made with.");
    }

    public function destroySshKey(Request $request, OperatorSshKey $operatorSshKey): RedirectResponse
    {
        $operatorSshKey->delete();
        Log::info('Operator SSH key removed', ['user_id' => $request->user()?->getKey(), 'fingerprint' => $operatorSshKey->fingerprint_md5]);

        return to_route('admin.servers')->with('success', "Removed {$operatorSshKey->name}. New servers won't get it; servers that already have it keep it until you remove it there.");
    }

    public function create(ServerCatalogue $catalogue, PodHostService $hosts): View
    {
        return view('admin.servers.create', [
            ...$catalogue->orderForm(),
            'podsEnabled' => (bool) config('lifna.pod.enabled'),
            'setupProblems' => config('lifna.pod.enabled') ? $hosts->setupProblems() : [],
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

    public function reenrol(Server $server, PodSshReenrolment $reenrolment): RedirectResponse
    {
        if (! $reenrolment->canRun($server)) {
            return back()->withErrors(['server' => "{$server->name} doesn't accept Lifna's SSH key. Use Show command and run it on the server yourself."]);
        }
        if ($reenrolment->running($server)) {
            return back()->with('success', "{$server->name} is already being re-enrolled.");
        }
        $reenrolment->markQueued($server);
        ReenrolPodOverSshJob::dispatch($server);
        Log::info('Pod re-enrol over SSH queued', ['server' => $server->slug, 'by' => auth()->id()]);

        return to_route('admin.servers')->with('success', "Re-enrolling {$server->name} over SSH. It takes a minute or two, and its sites keep serving. Refresh to see the new agent version.");
    }

    public function joinCommand(Server $server, PodHostService $hosts): RedirectResponse
    {
        try {
            $command = $hosts->joinCommand($server);
        } catch (ServerProviderException $e) {
            return back()->withErrors(['server' => $e->getMessage()]);
        }
        Log::info('Pod join command reissued', ['server' => $server->slug, 'by' => auth()->id()]);

        return to_route('admin.servers')
            ->with('success', "Run this as root on {$server->name} within the next " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes. Any earlier join command for it no longer works.')
            ->with('install_command', $command);
    }

    public function store(Request $request, PodHostService $hosts, ServerCatalogue $catalogue): RedirectResponse
    {
        if (! config('lifna.pod.enabled')) {
            return back()->withErrors(['provider' => 'Turn on Pods (LIFNA_POD_ENABLED) before adding one.']);
        }

        $rules = [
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
        $data['name'] = $this->suggestedNames()[$data['pool']];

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

    public function destroy(Request $request, Server $server, PodHostService $hosts): RedirectResponse
    {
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
            $wasOrder => "Declined the order for {$server->name}. Nothing was created at the provider.",
            $server->provider === 'manual' => "{$server->name} was removed. Its agent is disconnected; the machine itself is yours to shut down.",
            default => "{$server->name} was removed and deleted at the provider.",
        };

        return to_route('admin.servers')->with('success', $message);
    }

    public function rollOutRunner(Request $request, RunnerRolloutService $rollouts): RedirectResponse
    {
        if ($rollouts->isRunning()) {
            return to_route('admin.servers')->with('success', 'A rollout is already running. If a newer runner was published after it started, press Roll out now again once it finishes.');
        }

        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $rollouts->request($user);

        return to_route('admin.servers')->with('success', 'Rolling out the newest runner within a minute. Test environments go first, one site at a time, and it stops if a site fails to come back.');
    }
}
