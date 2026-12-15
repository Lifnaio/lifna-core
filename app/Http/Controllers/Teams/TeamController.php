<?php

namespace App\Http\Controllers\Teams;

use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Services\CurrentTeam;
use App\Services\TeamService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function create(): View
    {
        return view('teams.create');
    }

    public function store(Request $request, TeamService $teams, CurrentTeam $currentTeam): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        $team = $teams->create($request->user(), $data['name']);
        $currentTeam->switch($request->user(), $team);

        return redirect()->route('teams.show', $team)->with('success', "{$team->name} is ready. Invite your team next.");
    }

    public function show(Request $request, Team $team): View
    {
        $role = $team->roleOf($request->user());
        abort_unless($role, 404);

        return view('teams.show', [
            'team' => $team,
            'role' => $role,
            'members' => $team->members()->orderBy('name')->get(),
            'invitations' => $role->canManageMembers() ? $team->invitations()->pending()->with('inviter')->latest()->get() : collect(),
            'roles' => TeamRole::cases(),
            'siteCount' => $team->sites()->count(),
        ]);
    }

    public function update(Request $request, Team $team, TeamService $teams): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $teams->rename($team, $request->user(), $data['name']);

        return back()->with('success', 'Team renamed.');
    }

    public function destroy(Request $request, Team $team, TeamService $teams, CurrentTeam $currentTeam): RedirectResponse
    {
        $teams->delete($team, $request->user());
        $currentTeam->switch($request->user(), null);

        return redirect()->route('dashboard')->with('success', "Deleted {$team->name}. Its sites went back to the people who created them.");
    }

    public function switch(Request $request, CurrentTeam $currentTeam, ?Team $team = null): RedirectResponse
    {
        $currentTeam->switch($request->user(), $team);

        return redirect()->route('dashboard');
    }
}
