<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\SizeScheduleStatus;
use App\Enums\TeamRole;
use App\Exceptions\ServerTransferException;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PodEnrolmentToken;
use App\Models\Server;
use App\Models\ServerTransfer;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ServerTransferAnsweredNotification;
use App\Notifications\ServerTransferOfferNotification;
use App\Services\Billing\ServerBillingService;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Moves a server and every site on it to another workspace. Nothing on the machine changes, so the sites stay online;
 * what changes is who can open them and who is billed.
 */
class ServerTransferService
{
    public const int EXPIRES_IN_DAYS = 7;

    public function __construct(private readonly ServerBillingService $billing, private readonly ActionRecorder $actions) {}

    /** Giving a server away takes its sites too, so in a team it is an owner's decision, not an admin's. */
    public function canGive(Server $server, User $user): bool
    {
        if ($server->agency_id !== null || $server->isRevoked()) {
            return false;
        }

        return $server->workspace?->team_id !== null
            ? $server->workspace->roleOf($user) === TeamRole::Owner
            : $server->user_id === $user->id;
    }

    /**
     * Every workspace this person can put a server in.
     *
     * @return Collection<int, Workspace>
     */
    public function workspacesOf(User $user, ?Workspace $except = null): Collection
    {
        $workspaces = [Workspace::forUser($user)];
        $teams = $user->teams()->wherePivotIn('role', [TeamRole::Owner->value, TeamRole::Admin->value])->orderBy('teams.name')->get();
        foreach ($teams as $team) {
            $workspaces[] = Workspace::forTeam($team);
        }

        return new Collection(array_values(array_filter($workspaces, fn (Workspace $workspace): bool => $workspace->id !== $except?->id)));
    }

    /** @return Collection<int, Site> */
    public function sitesOn(Server $server): Collection
    {
        return Site::query()
            ->where(fn ($query) => $query->where('server_id', $server->id)
                ->orWhereIn('id', Environment::query()->where('server_id', $server->id)->select('site_id')))
            ->orderBy('name')->get();
    }

    /** Why the server can't move at all right now, whoever takes it; null when it can. */
    public function refusal(Server $server): ?string
    {
        if ($server->isAwaitingApproval()) {
            return "{$server->name} is still an order. It can move once Lifna has created it.";
        }
        if ($server->isResizing()) {
            return "{$server->name} is being resized. Move it once that finishes.";
        }

        $sites = $this->sitesOn($server);
        $moving = Action::query()->where('type', 'move')->whereIn('status', ['pending', 'running'])->whereIn('site_id', $sites->modelKeys())->first();
        if ($moving instanceof Action) {
            return "{$sites->find($moving->site_id)?->name} is moving to another server. Try again once that finishes.";
        }

        return null;
    }

    /** Why the server and its sites can't go to this workspace, with this person taking them; null when they can. */
    public function refusalFor(Server $server, Workspace $to, User $newOwner): ?string
    {
        $from = $server->workspace;
        if (! $from instanceof Workspace) {
            return "{$server->name} doesn't belong to a workspace.";
        }
        if ($from->id === $to->id) {
            return "{$server->name} is already in {$to->name()}.";
        }
        $refusal = $this->refusal($server);
        if ($refusal !== null) {
            return $refusal;
        }

        foreach ($this->sitesOn($server) as $site) {
            if ($this->isIn($site, $to)) {
                continue;
            }
            if (! $this->isIn($site, $from)) {
                return "{$server->name} also runs {$site->name}, which is in a different workspace. Move that site first.";
            }
            $elsewhere = Server::query()->whereKeyNot($server->id)
                ->where(fn ($query) => $query->whereNotNull('user_id')->orWhereNotNull('agency_id'))
                ->whereIn('id', Environment::query()->where('site_id', $site->id)->whereNotNull('server_id')->select('server_id'))->first();
            if ($elsewhere instanceof Server) {
                return "{$site->name} also runs on {$elsewhere->name}. All of its environments need to be on {$server->name} before it can move.";
            }
            if ($site->user_id === $newOwner->id) {
                continue;
            }
            // Its subscription and extras are charged to the present owner's card, which can't be handed on.
            if (! in_array($site->billing_status, WorkspaceBilling::NOT_PER_SITE, true)) {
                return "{$site->name} is still on the older per-site plan, which is paid by its present owner. Move it off that plan first.";
            }
            if ($site->agency_id !== null) {
                return "{$site->name} is linked to an agency account. Contact support to move it.";
            }
        }

        return null;
    }

    /** Moves it straight away, between two workspaces the same person runs. */
    public function move(Server $server, User $actor, Workspace $to): ServerTransfer
    {
        if (! $this->canGive($server, $actor) || $to->roleOf($actor)?->canManageMembers() !== true) {
            throw new ServerTransferException('You can only move servers you own, to a workspace you manage.');
        }

        return DB::transaction(function () use ($server, $actor, $to): ServerTransfer {
            $from = $server->workspace_id;
            $this->transfer($server, $to, $actor, $actor);

            return ServerTransfer::create([
                'server_id' => $server->id, 'from_workspace_id' => $from, 'to_workspace_id' => $to->id,
                'requested_by' => $actor->id, 'answered_by' => $actor->id, 'status' => ServerTransfer::COMPLETED, 'answered_at' => now(),
            ]);
        });
    }

    /**
     * Offers the server to someone else. Nothing changes until they accept, because they take on its cost.
     *
     * @return array{0: ServerTransfer, 1: string} the offer, and the token in its link
     */
    public function offer(Server $server, User $actor, string $email): array
    {
        if (! $this->canGive($server, $actor)) {
            throw new ServerTransferException('You can only offer servers you own.');
        }
        $email = mb_strtolower(trim($email));
        if ($email === mb_strtolower($actor->email)) {
            throw new ServerTransferException('That is your own address. Pick one of your workspaces instead.');
        }
        $refusal = $this->refusal($server);
        if ($refusal !== null) {
            throw new ServerTransferException($refusal);
        }

        $token = bin2hex(random_bytes(32));
        $transfer = DB::transaction(function () use ($server, $actor, $email, $token): ServerTransfer {
            Server::query()->whereKey($server->id)->lockForUpdate()->first();
            $this->closeOffers($server);

            return ServerTransfer::create([
                'server_id' => $server->id, 'from_workspace_id' => $server->workspace_id, 'requested_by' => $actor->id,
                'recipient_email' => $email, 'token_hash' => hash('sha256', $token), 'status' => ServerTransfer::PENDING,
                'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
            ]);
        });
        Notification::route('mail', $email)->notify(new ServerTransferOfferNotification($transfer, $token));

        return [$transfer, $token];
    }

    public function openOffer(Server $server): ?ServerTransfer
    {
        return ServerTransfer::query()->open()->where('server_id', $server->id)->latest('id')->first();
    }

    public function accept(ServerTransfer $transfer, User $user, Workspace $to): Server
    {
        if (! $transfer->isFor($user)) {
            throw new ServerTransferException('This offer was sent to a different email address.');
        }
        if ($to->roleOf($user)?->canManageMembers() !== true) {
            throw new ServerTransferException('Pick a workspace you manage.');
        }

        $server = DB::transaction(function () use ($transfer, $user, $to): Server {
            $offer = ServerTransfer::query()->open()->whereKey($transfer->id)->lockForUpdate()->first();
            $server = $offer?->server;
            // The person who offered it may have left the team, or the server may have moved on, since the email went out.
            if (! $offer instanceof ServerTransfer || ! $server instanceof Server || $server->workspace_id !== $offer->from_workspace_id
                || ! $offer->requester instanceof User || ! $this->canGive($server, $offer->requester)) {
                throw new ServerTransferException('This offer is no longer open. Ask for a new one.');
            }
            $offer->update(['status' => ServerTransfer::COMPLETED, 'to_workspace_id' => $to->id, 'answered_by' => $user->id, 'answered_at' => now()]);
            $this->transfer($server, $to, $user, $user);
            // The new owner never agreed to the extra cost. One already under way stays, so the server still comes back down.
            $server->sizeSchedules()->where('status', SizeScheduleStatus::Scheduled)
                ->update(['status' => SizeScheduleStatus::Cancelled, 'note' => 'The server moved to a new owner.']);

            return $server;
        });
        $transfer->requester?->notify(new ServerTransferAnsweredNotification($server->name, $user->name, true));

        return $server;
    }

    public function decline(ServerTransfer $transfer, User $user): void
    {
        if (! $transfer->isFor($user)) {
            throw new ServerTransferException('This offer was sent to a different email address.');
        }
        $closed = ServerTransfer::query()->open()->whereKey($transfer->id)
            ->update(['status' => ServerTransfer::DECLINED, 'answered_by' => $user->id, 'answered_at' => now()]);
        if ($closed === 1) {
            $transfer->requester?->notify(new ServerTransferAnsweredNotification($transfer->server->name ?? 'your server', $user->name, false));
        }
    }

    public function cancel(Server $server, User $actor): void
    {
        if (! $this->canGive($server, $actor)) {
            throw new ServerTransferException('You can only cancel offers of servers you own.');
        }
        $this->closeOffers($server);
    }

    private function closeOffers(Server $server): void
    {
        ServerTransfer::query()->where('server_id', $server->id)->where('status', ServerTransfer::PENDING)
            ->update(['status' => ServerTransfer::CANCELLED, 'answered_at' => now()]);
    }

    private function transfer(Server $server, Workspace $to, User $newOwner, User $actor): void
    {
        $server->setRawAttributes(Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
        $server->unsetRelations();
        $refusal = $this->refusalFor($server, $to, $newOwner);
        if ($refusal !== null) {
            throw new ServerTransferException($refusal);
        }

        $fromName = $server->workspace?->name() ?? '';
        $sites = $this->sitesOn($server)->reject(fn (Site $site): bool => $this->isIn($site, $to));
        $changesPerson = $server->user_id !== $newOwner->id;
        $nameTaken = $to->servers()->where('status', '!=', 'revoked')->where('name', $server->name)->exists();

        // Ends the present owner's bill today, so the days before the move are never charged to the new one.
        $this->billing->stop($server);
        $server->fill(['workspace_id' => $to->id, 'user_id' => $newOwner->id]);
        if ($nameTaken) {
            $server->name = Server::suggestName(Server::CUSTOMER_NAME, $to->servers()->getQuery());
        }
        if ($changesPerson) {
            $server->own_cost_pence = null;
            PodEnrolmentToken::query()->where('server_id', $server->id)->whereNull('used_at')->delete();
        }
        // Saving takes a place on the new workspace's plan, or throws when there is none.
        $server->save();
        $server->unsetRelations();
        $this->closeOffers($server);

        foreach ($sites as $site) {
            $this->moveSite($site, $to, $newOwner);
            $message = "Moved with {$server->name} from {$fromName} to {$to->name()}.";
            $this->actions->start('ownership_change', $site, null, $actor, $message)->succeed($message);
        }
        app(StagingServerService::class)->forgetUnusable($server);
    }

    private function moveSite(Site $site, Workspace $to, User $newOwner): void
    {
        $changes = ['team_id' => $to->team_id, 'user_id' => $newOwner->id];
        if ($site->user_id !== $newOwner->id) {
            // The older GitHub connection is the previous owner's own token, so it must not stay with the site.
            $changes['git_token'] = null;
        }
        $site->update($changes);
    }

    private function isIn(Site $site, Workspace $workspace): bool
    {
        return $workspace->team_id !== null
            ? $site->team_id === $workspace->team_id
            : $site->team_id === null && $site->user_id === $workspace->user_id;
    }
}
