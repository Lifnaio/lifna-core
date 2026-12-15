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
        $team = filled($data['team_id'] ?? null) ? $this->signedInUser($request)->teams()->whereKey($data['team_id'])->firstOrFail() : null;

        $teams->moveSite($site, $this->signedInUser($request), $team);

        return back()->with('success', $team ? "Moved {$site->name} to {$team->name}." : "Moved {$site->name} back to its creator's own sites.");
    }
}
