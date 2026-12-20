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
        $hours = $request->integer('hours', 24);
        $hours = array_key_exists($hours, RadarService::RANGES) ? $hours : 24;

        $view = in_array($request->string('view')->toString(), ['errors', 'performance'], true) ? $request->string('view')->toString() : 'errors';

        return view('sites.radar', [
            'site' => $site,
            'view' => $view,
            'overview' => $overview,
            'env' => $env,
            'securityUpdates' => $this->radar->securityUpdateCount($site),
            'issues' => $env ? $this->radar->latestIssues($env) : collect(),
            'deployments' => $env ? $this->radar->recentDeployments($env) : collect(),
            'hours' => $hours,
            'ranges' => RadarService::RANGES,
            'performance' => $env && $this->performance->enabled() ? $this->performance->summary($env, $hours) : null,
            'busiest' => $env && $this->performance->enabled() ? $this->performance->busiest($env, $hours) : [],
            'errorSeries' => $env ? $this->radar->errorEventSeries($env, $hours) : [],
        ]);
    }
}
