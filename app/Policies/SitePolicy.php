<?php

namespace App\Policies;

use App\Enums\TeamRole;
use App\Models\Site;
use App\Models\TeamMembership;
use App\Models\User;

class SitePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Site $site): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($this->ownsPersonally($user, $site) || $this->teamRole($user, $site) instanceof TeamRole) {
            return true;
        }

        return $site->agency_id && $user->agencies()->where('agencies.id', $site->agency_id)->exists();
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Site $site): bool
    {
        if ($user->isAdmin() || $this->ownsPersonally($user, $site) || $this->teamRole($user, $site)?->canChangeSites()) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
    }

    public function delete(User $user, Site $site): bool
    {
        if ($user->isAdmin() || $this->ownsPersonally($user, $site) || $this->teamRole($user, $site)?->canDeleteSites()) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
    }

    public function deploy(User $user, Site $site): bool
    {
        // Admins can always deploy (e.g. emergency rollback)
        if ($user->isAdmin()) {
            return true;
        }
        // Past-due → restricted/suspended/cancelled blocks deploys for everyone else
        if ($site->deploysBlocked()) {
            return false;
        }
        if ($this->ownsPersonally($user, $site) || $this->teamRole($user, $site)?->canChangeSites()) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
    }

    // Once a site is in a team, the team decides who has access, so removing someone from the team locks them out of sites they created there.
    private function ownsPersonally(User $user, Site $site): bool
    {
        return $site->user_id === $user->id && ! $site->team_id;
    }

    private function teamRole(User $user, Site $site): ?TeamRole
    {
        if (! $site->team_id) {
            return null;
        }

        return TeamMembership::query()->where('team_id', $site->team_id)->where('user_id', $user->id)->first()?->role;
    }

    private function hasAgencySiteManagerRole(User $user, Site $site): bool
    {
        if (! $site->agency_id) {
            return false;
        }

        if ($site->agency?->owner_id === $user->id) {
            return true;
        }

        return $user->agencyMemberships()
            ->where('agency_id', $site->agency_id)
            ->whereIn('role', ['owner', 'admin'])
            ->exists();
    }
}
