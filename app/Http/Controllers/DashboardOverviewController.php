<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\PilotTask;
use App\Services\CurrentTeam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DashboardOverviewController extends Controller
{
    public function failedDeploys(Request $request, CurrentTeam $currentTeam): View
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $siteIds = $currentTeam->sites($user)->pluck('id');

        $actions = Action::query()
            ->whereIn('site_id', $siteIds)
            ->where('type', 'deploy')
            ->where('status', 'failed')
            ->where('created_at', '>=', now()->subDay())
            ->latest()
            ->paginate(20);

        return view('dashboard.failed-deploys', ['actions' => $actions]);
    }

    public function securityUpdates(Request $request, CurrentTeam $currentTeam): View
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $siteIds = $currentTeam->sites($user)->pluck('id');

        $tasks = PilotTask::query()
            ->whereIn('site_id', $siteIds)
            ->whereIn('state', ['ready_for_review', 'needs_review'])
            ->with(['site', 'finding', 'findings'])
            ->latest()
            ->paginate(20);

        return view('dashboard.security-updates', ['tasks' => $tasks]);
    }
}
