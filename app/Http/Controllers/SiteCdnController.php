<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\BunnyCdnService;
use Illuminate\Http\Request;

class SiteCdnController extends Controller
{
    public function __construct(
        private readonly BunnyCdnService $bunny,
        private readonly ActionRecorder $recorder,
    ) {}

    public function enable(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        if (! $site->hasActiveBillingEntitlement()) {
            return back()->withErrors(['billing' => 'Activate billing before enabling Bunny CDN.']);
        }

        $action = $this->recorder->start('cdn', $site, null, $request->user(), "Enable Bunny CDN for {$site->name}");

        try {
            $site = $this->bunny->attachPullZone($site);
            if ($site->custom_domain) {
                $this->bunny->addCustomHostname($site);
            }
            $action->succeed('Bunny CDN enabled.');

            return back()->with('success', 'Bunny CDN enabled. Use the DNS target shown below to route traffic through Bunny.');
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            $action->fail($e->getMessage());

            return back()->withErrors(['cdn' => $e->getMessage()]);
        }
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
