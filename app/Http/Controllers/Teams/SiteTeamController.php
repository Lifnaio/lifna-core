<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\TeamService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SiteTeamController extends Controller
{
    public function update(Request $request, string $slug, TeamService $teams): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $data = $request->validate(['team_id' => ['nullable', 'integer']]);
        $team = filled($data['team_id'] ?? null) ? $request->user()->teams()->findOrFail($data['team_id']) : null;

        $teams->moveSite($site, $request->user(), $team);

        return back()->with('success', $team ? "Moved {$site->name} to {$team->name}." : "Moved {$site->name} back to its creator's own sites.");
    }
}
