<?php

namespace App\Services;

use App\Enums\TeamRole;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class TeamService
{
    public function create(User $owner, string $name): Team
    {
        return DB::transaction(function () use ($owner, $name): Team {
            $team = Team::create(['name' => trim($name), 'slug' => $this->uniqueSlug($name)]);
            $team->members()->attach($owner->id, ['role' => TeamRole::Owner]);

            return $team;
        });
    }

    public function rename(Team $team, User $actor, string $name): void
    {
        $this->assertCanManage($team, $actor);
        $team->update(['name' => trim($name)]);
    }

    public function changeRole(Team $team, User $actor, User $member, TeamRole $role): void
    {
        DB::transaction(function () use ($team, $actor, $member, $role): void {
            $current = $this->lockedRole($team, $member);
            $this->assertCanAssign($team, $actor, $current, $role);

            if ($current === TeamRole::Owner && $role !== TeamRole::Owner) {
                $this->assertAnotherOwner($team, $member);
            }

            $team->members()->updateExistingPivot($member->id, ['role' => $role]);
        });
    }

    public function removeMember(Team $team, User $actor, User $member): void
    {
        DB::transaction(function () use ($team, $actor, $member): void {
            $current = $this->lockedRole($team, $member);

            // Anyone may leave; removing someone else follows the same rules as changing their role.
            if (! $actor->is($member)) {
                $this->assertCanAssign($team, $actor, $current, null);
            }

            if ($current === TeamRole::Owner) {
                $this->assertAnotherOwner($team, $member);
            }

            $team->members()->detach($member->id);
        });
    }

    public function delete(Team $team, User $actor): void
    {
        if ($team->roleOf($actor) !== TeamRole::Owner) {
            throw new AuthorizationException('Only an owner can delete the team.');
        }

        $workspace = Workspace::where('team_id', $team->id)->first();
        if ($workspace instanceof Workspace) {
            $subscription = $workspace->subscription();
            if ($subscription?->isPaid() === true && ! $subscription->hasEnded()) {
                throw new InvalidArgumentException('Cancel the team\'s plan and wait for it to end before deleting the team.');
            }
            if ($workspace->servers()->where('status', '!=', 'revoked')->exists()) {
                throw new InvalidArgumentException('Move or remove the team\'s servers before deleting the team.');
            }
        }

        DB::transaction(function () use ($team): void {
            // Sites go back to the person who created them rather than disappearing with the team.
            $team->sites()->update(['team_id' => null]);
            $team->invitations()->delete();
            $team->delete();
        });
    }

    /** A null team moves the site back to its creator's personal sites. */
    public function moveSite(Site $site, User $actor, ?Team $team): void
    {
        if (! $actor->can('delete', $site)) {
            throw new AuthorizationException('You cannot move this site.');
        }

        if ($team && ! $team->roleOf($actor)?->canChangeSites()) {
            throw new AuthorizationException('You can only move sites into teams where you can change sites.');
        }

        $site->update(['team_id' => $team?->id]);
        if ($site->stagingServer?->acceptsSite($site) === false) {
            $site->update(['staging_server_id' => null]);
        }
    }

    /**
     * Admins manage members, but only owners can create, demote or remove owners,
     * so an admin can never take over or lock out the people who own the team.
     */
    public function assertCanAssign(Team $team, User $actor, ?TeamRole $current, ?TeamRole $new): void
    {
        $actorRole = $this->assertCanManage($team, $actor);

        if (($current === TeamRole::Owner || $new === TeamRole::Owner) && $actorRole !== TeamRole::Owner) {
            throw new AuthorizationException('Only an owner can add, change or remove owners.');
        }
    }

    private function assertCanManage(Team $team, User $actor): TeamRole
    {
        $role = $team->roleOf($actor);

        if (! $role?->canManageMembers()) {
            throw new AuthorizationException('You cannot manage this team.');
        }

        return $role;
    }

    private function lockedRole(Team $team, User $member): TeamRole
    {
        // Lock every membership row so two concurrent demotions can't both pass the last-owner check.
        $rows = DB::table('team_user')->where('team_id', $team->id)->lockForUpdate()->get();
        $row = $rows->firstWhere('user_id', $member->id);

        if (! $row) {
            throw new InvalidArgumentException('That person is not a member of this team.');
        }

        return TeamRole::from($row->role);
    }

    private function assertAnotherOwner(Team $team, User $member): void
    {
        $otherOwners = DB::table('team_user')
            ->where('team_id', $team->id)
            ->where('role', TeamRole::Owner->value)
            ->where('user_id', '!=', $member->id)
            ->exists();

        if (! $otherOwners) {
            throw new InvalidArgumentException('A team must keep at least one owner.');
        }
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'team';
        $slug = $base;

        for ($i = 2; Team::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
