<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\PerformanceService;
use App\Services\RadarService;
use App\Services\SelectedEnvironment;
use App\Services\UptimeMonitorService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SiteRadarController extends Controller
{
    public function __construct(
        private readonly RadarService $radar,
        private readonly PerformanceService $performance,
        private readonly UptimeMonitorService $uptime,
    ) {}

    public function show(Request $request, string $slug, SelectedEnvironment $selected): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        $env = $selected->orProduction($site);
        $overview = $this->radar->overview($site, $env);
        $hours = $request->integer('hours', 24);
        $hours = array_key_exists($hours, RadarService::RANGES) ? $hours : 24;

        $view = in_array($request->string('view')->toString(), ['errors', 'performance', 'uptime'], true) ? $request->string('view')->toString() : 'errors';

        return view('sites.radar', [
            'site' => $site,
            'view' => $view,
            'overview' => $overview,
            'env' => $env,
            'securityUpdates' => $this->radar->securityUpdateCount($site),
            'issues' => $env instanceof \App\Models\Environment ? $this->radar->latestIssues($env) : collect(),
            'deployments' => $env instanceof \App\Models\Environment ? $this->radar->recentDeployments($env) : collect(),
            'hours' => $hours,
            'ranges' => RadarService::RANGES,
            'performance' => $env && $this->performance->enabled() ? $this->performance->summary($env, $hours) : null,
            'busiest' => $env && $this->performance->enabled() ? $this->performance->busiest($env, $hours) : [],
            'uptimeEnabled' => $this->uptime->enabled(),
            'availability' => $env instanceof \App\Models\Environment ? $this->uptime->availability($env, $hours) : null,
            'uptimeStatus' => $env instanceof \App\Models\Environment ? $this->uptime->currentStatus($env) : UptimeMonitorService::UNKNOWN,
            'uptimeIncidents' => $env instanceof \App\Models\Environment ? $this->uptime->recentIncidents($env) : collect(),
            'uptimeServerIssue' => $env instanceof \App\Models\Environment ? $this->uptime->unreachableServer($env) : null,
            'statusPageUrl' => config('lifna.uptime.status_page_url'),
            'errorSeries' => $env instanceof \App\Models\Environment ? $this->radar->errorEventSeries($env, $hours) : [],
        ]);
    }
}
