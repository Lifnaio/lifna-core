<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\PerformanceService;
use App\Services\RadarService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteRadarController extends Controller
{
    public function __construct(
        private readonly RadarService $radar,
        private readonly PerformanceService $performance,
    ) {}

    public function show(Request $request, string $slug): View
    {
        abort_unless($this->radar->enabled(), 404);

        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        $overview = $this->radar->overview($site);
        $selected = collect($overview)->first(fn (array $row): bool => $row['env']->slug === $request->string('env')->toString())
            ?? collect($overview)->first(fn (array $row): bool => $row['env']->isProduction())
            ?? ($overview[0] ?? null);
        $env = $selected['env'] ?? null;

        return view('sites.radar', [
            'site' => $site,
            'overview' => $overview,
            'env' => $env,
            'summary' => $this->radar->siteSummary($site, $overview),
            'issues' => $env ? $this->radar->latestIssues($env) : collect(),
            'deployments' => $env ? $this->radar->recentDeployments($env) : collect(),
            'performance' => $env && $this->performance->enabled() ? $this->performance->summary($env, 24) : null,
        ]);
    }
}
