<?php

namespace App\Http\Controllers\Teams;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Models\User;
use App\Services\CurrentTeam;
use App\Services\TeamService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class TeamMemberController extends Controller
{
    public function update(Request $request, Team $team, User $member, TeamService $teams): RedirectResponse
    {
        $data = $request->validate(['role' => ['required', Rule::enum(TeamRole::class)]]);

        try {
            $teams->changeRole($team, $this->signedInUser($request), $member, TeamRole::from($data['role']));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['role' => $e->getMessage()]);
        }

        return back()->with('success', "{$member->name} is now " . TeamRole::from($data['role'])->label() . '.');
    }

    public function destroy(Request $request, Team $team, User $member, TeamService $teams, CurrentTeam $currentTeam): RedirectResponse
    {
        $actor = $this->signedInUser($request);

        try {
            $teams->removeMember($team, $actor, $member);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['member' => $e->getMessage()]);
        }

        if ($actor->is($member)) {
            $currentTeam->switch($actor, null);

            return redirect()->route('dashboard')->with('success', "You left {$team->name}.");
        }

        return back()->with('success', "Removed {$member->name} from {$team->name}.");
    }
}
