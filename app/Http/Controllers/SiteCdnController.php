<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\BunnyCdnService;
use App\Services\SiteCdnSetup;
use Illuminate\Http\Request;

class SiteCdnController extends Controller
{
    public function __construct(
        private readonly BunnyCdnService $bunny,
        private readonly ActionRecorder $recorder,
        private readonly SiteCdnSetup $setup,
    ) {}

    public function enable(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        if (! $site->hasActiveBillingEntitlement()) {
            return back()->withErrors(['billing' => 'Activate billing before turning on the CDN.']);
        }

        if (! $this->setup->run($site, $request->user())) {
            return back()->withErrors(['cdn' => 'The CDN is not fully set up yet. Visitors are not affected. Try again in a minute.']);
        }

        return back()->with('success', 'The CDN is on. Point your domains at the address shown on this page.');
    }

    public function purge(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $action = $this->recorder->start('cdn', $site, null, $request->user(), "Purge Bunny CDN cache for {$site->name}");

        try {
            $this->bunny->purge($site);
            $action->succeed('Bunny CDN cache purged.');

            return back()->with('success', 'Bunny CDN cache purge requested.');
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            $action->fail($e->getMessage());

            return back()->withErrors(['cdn' => $e->getMessage()]);
        }
    }
}
