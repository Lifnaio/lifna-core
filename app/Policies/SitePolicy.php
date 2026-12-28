<?php

namespace App\Policies;

use App\Enums\TeamRole;
use App\Models\Site;
use App\Models\TeamMembership;
use App\Models\User;
use App\Services\SupportAccess;

class SitePolicy
{
    public function __construct(private readonly SupportAccess $support) {}

    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, Site $site): bool
    {
        if ($this->viewAsMember($user, $site)) {
            return true;
        }

        return $this->support->permits($user, $site);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Site $site): bool
    {
        if ($this->changesAsMember($user, $site)) {
            return true;
        }

        return $this->support->permits($user, $site);
    }

    /** Support access never covers this: it also guards moving a site to another team, which would outlast the access. */
    public function delete(User $user, Site $site): bool
    {
        if ($this->ownsPersonally($user, $site) || $this->teamRole($user, $site)?->canDeleteSites()) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
    }

    public function deploy(User $user, Site $site): bool
    {
        // An unpaid site can't be deployed, except by an administrator who may already use it (e.g. emergency rollback).
        if ($site->deploysBlocked() && ! $user->isAdmin()) {
            return false;
        }

        return $this->update($user, $site);
    }

    /** Access in the person's own right. Unlike view, asking this never counts as an administrator opening the site. */
    public function viewAsMember(User $user, Site $site): bool
    {
        if ($this->ownsPersonally($user, $site) || $this->teamRole($user, $site) instanceof TeamRole) {
            return true;
        }

        return $site->agency_id && $user->agencies()->where('agencies.id', $site->agency_id)->exists();
    }

    /** Only the customer's own people: an administrator must not be able to let themselves in. */
    public function manageSupportAccess(User $user, Site $site): bool
    {
        return $this->changesAsMember($user, $site);
    }

    private function changesAsMember(User $user, Site $site): bool
    {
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
