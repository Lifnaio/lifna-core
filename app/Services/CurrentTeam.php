<?php

namespace App\Services;

use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;

class CurrentTeam
{
    private const string SESSION_KEY = 'current_team_id';

    public function __construct(private readonly Session $session) {}

    /** Null means the person's own sites. */
    public function for(User $user): ?Team
    {
        $id = $this->session->get(self::SESSION_KEY);

        // Re-check membership on every request: the person may have been removed since they switched.
        return $id ? $user->teams()->whereKey($id)->first() : null;
    }

    public function workspace(User $user): Workspace
    {
        $team = $this->for($user);

        return $team instanceof Team ? Workspace::forTeam($team) : Workspace::forUser($user);
    }

    public function switch(User $user, ?Team $team): void
    {
        if (! $team instanceof Team) {
            $this->session->forget(self::SESSION_KEY);

            return;
        }

        if (! $team->hasMember($user)) {
            throw new AuthorizationException('You are not a member of that team.');
        }

        $this->session->put(self::SESSION_KEY, $team->id);
    }

    /** @return Builder<Site> */
    public function sites(User $user): Builder
    {
        $team = $this->for($user);

        return $team instanceof Team
            ? Site::query()->where('sites.team_id', $team->id)
            : Site::query()->where('sites.user_id', $user->id)->whereNull('sites.team_id');
    }
}
