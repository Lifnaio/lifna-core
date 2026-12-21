<?php

namespace App\Http\Controllers;

use App\Models\Environment;
use App\Models\Site;
use App\Services\PerformanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class EnvironmentPerformanceController extends Controller
{
    public const array RANGES = [24 => 'Last 24 hours', 72 => 'Last 3 days', 168 => 'Last 7 days'];

    public function __construct(private readonly PerformanceService $performance) {}

    public function show(Request $request, string $slug, string $envSlug): RedirectResponse
    {
        abort_unless($this->performance->enabled(), 404);

        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);
        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();
        if (! $env instanceof Environment) {
            abort(404);
        }

        $hours = $request->integer('hours', 24);

        // Performance is a view of the site's Monitoring page now.
        return redirect()->route('sites.radar', array_filter([
            $site->slug,
            'env' => $env->slug,
            'view' => 'performance',
            'hours' => array_key_exists($hours, self::RANGES) && $hours !== 24 ? $hours : null,
        ]));
    }
}
