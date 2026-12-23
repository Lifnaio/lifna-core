<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\Demo\DemoMode;
use App\Services\SiteAddonService;
use Illuminate\Http\Request;

/**
 * Storage upsell — adds/removes 10 GB blocks to the site's Stripe subscription.
 *
 * The actual Stripe call is gated on a configured price ID. While that's missing
 * (e.g. local dev, or before launch), we still update the local count so the UI
 * works and the math is right — we just don't bill. Wire LIFNA_STORAGE_STRIPE_PRICE_ID
 * before going live.
 */
class StorageController extends Controller
{
    public function refresh(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        // Re-measure NOW (synchronous — fast for most sites: a couple of `du` calls
        // per env). If a future site is large enough that this gets slow we'll
        // queue a CollectUsageJob instead.
        $service = app(\App\Services\UsageService::class);
        // A demo has nothing to measure: the simulated provisioner answers with made-up numbers, which would
        // replace the example figures every other page is built from.
        if (! DemoMode::enabled()) {
            $service->collectUsage($site);
        }

        // AJAX caller (auto-refresh on site page load) wants the fresh card
        // back inline so it can swap the whole body without a page reload.
        // Returning rendered HTML rather than raw values keeps the bar
        // widths, colour thresholds, and warning blocks owned by Blade.
        if ($request->expectsJson()) {
            $site->load('currentUsage');
            $storage = $service->storageStatus($site);
            $html = view('sites._storage_card_body', ['site' => $site, 'storage' => $storage])->render();

            return response()->json([
                'html' => $html,
                'recorded_at_human' => $storage['recorded_at']?->diffForHumans(),
            ]);
        }

        return back()->with('success', 'Storage usage refreshed.');
    }

    public function buy(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $request->validate(['blocks' => ['required', 'integer', 'min:1', 'max:50']]);

        $newQty = $site->storage_addon_blocks + $request->integer('blocks');
        $extra = ($newQty * config()->integer('lifna.storage.block_mb')) / 1024;
        $result = app(SiteAddonService::class)->setBlocks($site, SiteAddonService::STORAGE, $newQty, "Storage updated. You now have +{$extra} GB on top of the included allowance.");

        return back()->with($result['level'], $result['message']);
    }

    public function remove(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $request->validate(['blocks' => ['required', 'integer', 'min:1', 'max:50']]);

        $newQty = max(0, $site->storage_addon_blocks - $request->integer('blocks'));
        $result = app(SiteAddonService::class)->setBlocks($site, SiteAddonService::STORAGE, $newQty, "Storage addon adjusted to {$newQty} block(s).");

        return back()->with($result['level'], $result['message']);
    }
}
