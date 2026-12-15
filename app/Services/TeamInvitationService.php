<?php

namespace App\Services;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Notifications\TeamInvitationNotification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;

class TeamInvitationService
{
    public const EXPIRES_IN_DAYS = 7;

    public function __construct(private readonly TeamService $teams) {}

    public function invite(Team $team, User $actor, string $email, TeamRole $role): TeamInvitation
    {
        $this->teams->assertCanAssign($team, $actor, null, $role);
        $email = mb_strtolower(trim($email));

        if ($team->members()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw new InvalidArgumentException('That person is already a member.');
        }

        [$invitation, $token] = DB::transaction(function () use ($team, $actor, $email, $role): array {
            // One live invitation per address, so an old link can't be used after a new one with a different role.
            $team->invitations()->where('email', $email)->whereNull('accepted_at')->delete();

            $token = $this->newToken();
            $invitation = $team->invitations()->create([
                'email' => $email,
                'role' => $role,
                'token_hash' => hash('sha256', $token),
                'invited_by' => $actor->id,
                'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
            ]);

            return [$invitation, $token];
        });

        $this->send($invitation, $token);

        return $invitation;
    }

    public function resend(TeamInvitation $invitation, User $actor): void
    {
        $this->teams->assertCanAssign($invitation->team, $actor, null, $invitation->role);

        $token = $this->newToken();
        $invitation->update([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
        ]);

        $this->send($invitation, $token);
    }

    public function revoke(TeamInvitation $invitation, User $actor): void
    {
        $this->teams->assertCanAssign($invitation->team, $actor, null, $invitation->role);
        $invitation->delete();
    }

    public function accept(TeamInvitation $invitation, User $user): Team
    {
        if (mb_strtolower($user->email) !== $invitation->email) {
            throw new AuthorizationException('This invitation was sent to a different email address.');
        }

        return DB::transaction(function () use ($invitation, $user): Team {
            $fresh = TeamInvitation::pending()->whereKey($invitation->id)->lockForUpdate()->first();

            if (! $fresh) {
                throw new InvalidArgumentException('This invitation has expired or has already been used.');
            }

            $team = $fresh->team;

            if (! $team->hasMember($user)) {
                $team->members()->attach($user->id, ['role' => $fresh->role]);
            }

            $fresh->update(['accepted_at' => now()]);

            return $team;
        });
    }

    private function send(TeamInvitation $invitation, string $token): void
    {
        Notification::route('mail', $invitation->email)
            ->notify(new TeamInvitationNotification($invitation, $token));
    }

    private function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }
}
