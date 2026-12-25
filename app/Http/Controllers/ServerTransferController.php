<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\SizeScheduleStatus;
use App\Exceptions\ServerTransferException;
use App\Models\Server;
use App\Models\ServerTransfer;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\FeeTerms;
use App\Services\Billing\ServerMonthlyPrice;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\CurrentTeam;
use App\Services\Demo\DemoMode;
use App\Services\ServerTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Moving a server, with its sites, to another workspace or to someone else. */
class ServerTransferController extends Controller
{
    public function __construct(
        private readonly ServerTransferService $transfers,
        private readonly WorkspaceBilling $billing,
        private readonly ServerMonthlyPrice $prices,
        private readonly CurrentTeam $currentTeam,
    ) {}

    public function create(Request $request, Server $server): View
    {
        $user = $this->signedInUser($request);
        abort_unless($this->transfers->canGive($server, $user), 404);

        return view('servers.transfer', [
            'server' => $server,
            'sites' => $this->transfers->sitesOn($server),
            'choices' => $this->choices($server, $user),
            'refusal' => $this->transfers->refusal($server),
            'hasPlannedSizes' => $server->sizeSchedules()->where('status', SizeScheduleStatus::Scheduled)->exists(),
            'offer' => $this->transfers->openOffer($server),
        ]);
    }

    public function store(Request $request, Server $server): RedirectResponse
    {
        $user = $this->signedInUser($request);
        abort_unless($this->transfers->canGive($server, $user), 404);
        $data = $request->validate([
            'to' => ['required', 'string', 'max:30'],
            'email' => ['nullable', Rule::requiredIf($request->input('to') === 'person'), 'email', 'max:255'],
        ], ['to.required' => 'Choose where the server goes.', 'email.required' => 'Enter the email address of the new owner.']);

        try {
            if ($data['to'] === 'person') {
                [$transfer, $token] = $this->transfers->offer($server, $user, (string) $data['email']);

                // Nobody reads a demo's email, so the tester gets the link here.
                return to_route('servers.transfer', $server)
                    ->with('success', "Sent the offer to {$transfer->recipient_email}. {$server->name} stays with you until they accept.")
                    ->with('demo_offer_link', DemoMode::enabled() ? route('server-offers.show', $token) : null);
            }
            $to = $this->workspace($user, $data['to']);
            $this->transfers->move($server, $user, $to);
        } catch (ServerTransferException $e) {
            return back()->withInput()->withErrors([$data['to'] === 'person' ? 'email' : 'to' => $e->getMessage()]);
        }

        return $this->openIn($user, $server, $to, "{$server->name} now belongs to {$to->name()}.");
    }

    public function destroy(Request $request, Server $server): RedirectResponse
    {
        $user = $this->signedInUser($request);
        abort_unless($this->transfers->canGive($server, $user), 404);
        $this->transfers->cancel($server, $user);

        return to_route('servers.transfer', $server)->with('success', "Cancelled the offer. {$server->name} stays with you.");
    }

    public function show(Request $request, string $token): View
    {
        $user = $this->signedInUser($request);
        $transfer = ServerTransfer::findOpenByToken($token);
        $server = $transfer?->server;
        $mine = $transfer instanceof ServerTransfer && $server instanceof Server && $transfer->isFor($user);

        return view('servers.offer', [
            'transfer' => $server instanceof Server && ! $server->isRevoked() ? $transfer : null,
            'server' => $server,
            'biggerSize' => $mine ? $server->sizeSchedules()->where('status', SizeScheduleStatus::Up)->first() : null,
            'token' => $token,
            'mine' => $mine,
            'sites' => $mine ? $this->transfers->sitesOn($server) : collect(),
            'choices' => $mine ? $this->choices($server, $user) : [],
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $user = $this->signedInUser($request);
        $data = $request->validate(['to' => ['required', 'string', 'max:30']], ['to.required' => 'Choose a workspace for the server.']);
        $transfer = ServerTransfer::findOpenByToken($token);
        if (! $transfer instanceof ServerTransfer) {
            return to_route('server-offers.show', $token);
        }

        try {
            $to = $this->workspace($user, $data['to']);
            $server = $this->transfers->accept($transfer, $user, $to);
        } catch (ServerTransferException $e) {
            return back()->withInput()->withErrors(['to' => $e->getMessage()]);
        }

        return $this->openIn($user, $server, $to, "{$server->name} is yours, in {$to->name()}.");
    }

    public function decline(Request $request, string $token): RedirectResponse
    {
        $transfer = ServerTransfer::findOpenByToken($token);
        if (! $transfer instanceof ServerTransfer) {
            return to_route('server-offers.show', $token);
        }

        try {
            $this->transfers->decline($transfer, $this->signedInUser($request));
        } catch (ServerTransferException $e) {
            return back()->withErrors(['to' => $e->getMessage()]);
        }

        return to_route('servers.index')->with('success', 'Declined. The server stays with its present owner.');
    }

    /** Opens the workspace the server went to, since that is the only place it is listed now. */
    private function openIn(User $user, Server $server, Workspace $to, string $message): RedirectResponse
    {
        $this->currentTeam->switch($user, $to->team instanceof Team ? $to->team : null);

        return to_route('servers.show', $server)->with('success', $message);
    }

    private function workspace(User $user, string $id): Workspace
    {
        return $this->transfers->workspacesOf($user)->first(fn (Workspace $workspace): bool => (string) $workspace->id === $id)
            ?? throw new ServerTransferException('Pick a workspace you manage.');
    }

    /** @return list<array{workspace: Workspace, refusal: string|null, pence: int|null}> the ones it can go to first */
    private function choices(Server $server, User $user): array
    {
        return array_values($this->transfers->workspacesOf($user, $server->workspace)->map(fn (Workspace $workspace): array => [
            'workspace' => $workspace,
            'refusal' => $this->transfers->refusalFor($server, $workspace, $user) ?? $this->billing->newServerRefusal($workspace),
            'pence' => $this->prices->pence($server, FeeTerms::forWorkspace($workspace, $user)),
        ])->sortBy(fn (array $choice): int => $choice['refusal'] === null ? 0 : 1)->all());
    }
}
