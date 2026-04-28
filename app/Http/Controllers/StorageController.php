<?php

namespace App\Http\Controllers;

use App\Models\Site;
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
    public function refresh(string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        // Re-measure NOW (synchronous — fast for most sites: a couple of `du` calls
        // per env). If a future site is large enough that this gets slow we'll
        // queue a CollectUsageJob instead.
        app(\App\Services\UsageService::class)->collectUsage($site);

        return back()->with('success', 'Storage usage refreshed.');
    }

    public function buy(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $request->validate(['blocks' => ['required', 'integer', 'min:1', 'max:50']]);

        $newQty = $site->storage_addon_blocks + (int) $request->input('blocks');
        $this->syncStripeQuantity($site, $newQty);
        $site->update(['storage_addon_blocks' => $newQty]);

        $blockMb = (int) config('lifna.storage.block_mb');
        $extra = ($newQty * $blockMb) / 1024;

        return back()->with('success', "Storage updated. You now have +{$extra} GB on top of the included allowance.");
    }

    public function remove(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $request->validate(['blocks' => ['required', 'integer', 'min:1', 'max:50']]);

        $newQty = max(0, $site->storage_addon_blocks - (int) $request->input('blocks'));
        $this->syncStripeQuantity($site, $newQty);
        $site->update(['storage_addon_blocks' => $newQty]);

        return back()->with('success', "Storage addon adjusted to {$newQty} block(s).");
    }

    private function syncStripeQuantity(Site $site, int $blocks): void
    {
        $priceId = config('lifna.storage.stripe_price_id');
        if (! $priceId || ! $site->user?->subscribed('default')) {
            // Either not configured yet, or the site owner doesn't have a base
            // subscription. The local count still updates so UI/admin can see intent.
            return;
        }

        $subscription = $site->user->subscription('default');
        if ($blocks === 0) {
            if ($subscription->hasPrice($priceId)) {
                $subscription->removePrice($priceId);
            }

            return;
        }
        if ($subscription->hasPrice($priceId)) {
            $subscription->updateQuantity($blocks, $priceId);
        } else {
            $subscription->addPrice($priceId, $blocks);
        }
    }
}
