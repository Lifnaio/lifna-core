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
    public function refresh(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        // Re-measure NOW (synchronous — fast for most sites: a couple of `du` calls
        // per env). If a future site is large enough that this gets slow we'll
        // queue a CollectUsageJob instead.
        $service = app(\App\Services\UsageService::class);
        $service->collectUsage($site);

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

        $newQty = $site->storage_addon_blocks + (int) $request->input('blocks');
        $site->update(['storage_addon_blocks' => $newQty]);
        $stripeSynced = $this->syncStripeQuantity($site->fresh(['user']), $newQty);

        $blockMb = (int) config('lifna.storage.block_mb');
        $extra = ($newQty * $blockMb) / 1024;
        $message = "Storage updated. You now have +{$extra} GB on top of the included allowance.";

        return back()->with($stripeSynced ? 'success' : 'warning', $stripeSynced ? $message : $message . ' Stripe billing sync is pending.');
    }

    public function remove(Request $request, string $slug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $request->validate(['blocks' => ['required', 'integer', 'min:1', 'max:50']]);

        $newQty = max(0, $site->storage_addon_blocks - (int) $request->input('blocks'));
        $site->update(['storage_addon_blocks' => $newQty]);
        $stripeSynced = $this->syncStripeQuantity($site->fresh(['user']), $newQty);

        return back()->with($stripeSynced ? 'success' : 'warning', $stripeSynced
            ? "Storage addon adjusted to {$newQty} block(s)."
            : "Storage addon adjusted to {$newQty} block(s). Stripe billing sync is pending.");
    }

    private function syncStripeQuantity(Site $site, int $blocks): bool
    {
        $priceId = config('lifna.storage.stripe_price_id');
        if ($site->isBillingExempt() || ! $priceId || ! $site->user?->subscribed('default')) {
            // Either not configured yet, or the site owner doesn't have a base
            // subscription. The local count still updates so UI/admin can see intent.
            return true;
        }

        try {
            $subscription = $site->user->subscription('default');
            if ($blocks === 0) {
                if ($subscription->hasPrice($priceId)) {
                    $subscription->removePrice($priceId);
                }

                return true;
            }

            if ($subscription->hasPrice($priceId)) {
                $subscription->updateQuantity($blocks, $priceId);
            } else {
                $subscription->addPrice($priceId, $blocks);
            }

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
