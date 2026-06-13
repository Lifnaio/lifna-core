<?php

namespace App\Policies;

use App\Models\Site;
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
        if ($site->user_id === $user->id) {
            return true;
        }
        if ($site->agency_id && $user->agencies()->where('agencies.id', $site->agency_id)->exists()) {
            return true;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Site $site): bool
    {
        if ($user->isAdmin() || $site->user_id === $user->id) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
    }

    public function delete(User $user, Site $site): bool
    {
        if ($user->isAdmin() || $site->user_id === $user->id) {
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
        if ($site->user_id === $user->id) {
            return true;
        }

        return $this->hasAgencySiteManagerRole($user, $site);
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
