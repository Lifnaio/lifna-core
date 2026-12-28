<?php

namespace App\Http\Controllers;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Services\CurrentTeam;
use App\Services\SiteOverview;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function __invoke(Request $request, CurrentTeam $currentTeam, SiteOverview $siteOverview): View
    {
        $query = trim((string) $request->query('q', ''));
        $user = $request->user();
        assert($user !== null);
        $siteIds = $currentTeam->sites($user)->pluck('sites.id');

        $sites = collect();
        $environments = collect();
        $actions = collect();

        if ($query !== '') {
            $like = '%' . addcslashes($query, '%_\\') . '%';

            $sites = Site::query()
                ->whereIn('id', $siteIds)
                ->where(function ($siteQuery) use ($like): void {
                    $siteQuery
                        ->where('name', 'like', $like)
                        ->orWhere('slug', 'like', $like)
                        ->orWhere('custom_domain', 'like', $like)
                        ->orWhere('git_remote_url', 'like', $like);
                })
                ->with(['environments' => fn ($environmentQuery) => $environmentQuery->latest()])
                ->latest()
                ->limit(8)
                ->get();

            $environments = Environment::query()
                ->whereIn('site_id', $siteIds)
                ->where(function ($environmentQuery) use ($like): void {
                    $environmentQuery
                        ->where('name', 'like', $like)
                        ->orWhere('slug', 'like', $like)
                        ->orWhere('branch', 'like', $like)
                        ->orWhere('url', 'like', $like)
                        ->orWhere('custom_domain', 'like', $like);
                })
                ->with('site')
                ->latest()
                ->limit(8)
                ->get();

            $actions = Action::query()
                ->whereIn('site_id', $siteIds)
                ->where(function ($actionQuery) use ($like): void {
                    $actionQuery
                        ->where('type', 'like', $like)
                        ->orWhere('status', 'like', $like)
                        ->orWhere('message', 'like', $like);
                })
                ->with(['site', 'environment'])
                ->latest()
                ->limit(8)
                ->get();
        }

        return view('search.index', [
            'query' => $query,
            'sites' => $sites,
            'environments' => $environments,
            'actions' => $actions,
            'siteOverview' => $siteOverview,
            'notLive' => Site::query()->whereIn('id', $environments->pluck('site_id'))->get()->mapWithKeys(fn (Site $site): array => [$site->id => $siteOverview->notLiveEnvironments($site)])->all(),
        ]);
    }
}
