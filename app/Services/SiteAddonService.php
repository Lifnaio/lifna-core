<?php

namespace App\Services;

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;

/**
 * Storage and visitor add-on blocks. Each block is a Stripe subscription item
 * quantity; Cashier prorates quantity changes, so adding charges the rest of
 * the month and removing credits it.
 */
class SiteAddonService
{
    public const STORAGE = 'storage';

    public const VISITORS = 'visitors';

    public const MAX_BLOCKS = 50;

    public function __construct(private readonly UsageService $usage) {}

    public function blocks(Site $site, string $addon): int
    {
        return $addon === self::STORAGE ? (int) $site->storage_addon_blocks : (int) $site->visitor_addon_blocks;
    }

    /**
     * Why removing one block isn't allowed right now, or null when it is.
     */
    public function removalBlockedReason(Site $site, string $addon): ?string
    {
        $blocks = $this->blocks($site, $addon);
        if ($blocks === 0) {
            return 'This site has no ' . $this->noun($addon) . ' add-ons.';
        }

        if ($addon === self::STORAGE) {
            $usedMb = $this->usage->storageUsedMb($site);
            $newQuotaMb = $this->usage->storageQuotaMb($site) - config()->integer('lifna.storage.block_mb');
            if ($usedMb > $newQuotaMb) {
                return sprintf('This site uses %s GB, more than the %s GB it would have left.', number_format($usedMb / 1024, 1), number_format($newQuotaMb / 1024, 1));
            }

            return null;
        }

        $record = $site->currentUsage;
        $used = $record instanceof UsageRecord ? (int) $record->unique_visitors : 0;
        $newAllowance = $this->usage->visitorAllowance($site) - config()->integer('lifna.visitors.block_size');
        if ($used > $newAllowance) {
            return sprintf('This site has had %s visitors this month, more than the %s it would have left.', number_format($used), number_format($newAllowance));
        }

        return null;
    }

    /**
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    public function add(Site $site, string $addon): array
    {
        $blocks = $this->blocks($site, $addon);
        if ($blocks >= self::MAX_BLOCKS) {
            return ['level' => 'error', 'message' => 'This site already has the most ' . $this->noun($addon) . ' add-ons we offer. Contact support for more.'];
        }

        return $this->setBlocks($site, $addon, $blocks + 1, 'Added ' . $this->blockLabel($addon) . '.');
    }

    /**
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    public function remove(Site $site, string $addon): array
    {
        $site->loadMissing('currentUsage');
        $reason = $this->removalBlockedReason($site, $addon);
        if ($reason !== null) {
            return ['level' => 'error', 'message' => $reason];
        }

        return $this->setBlocks($site, $addon, $this->blocks($site, $addon) - 1, 'Removed ' . $this->blockLabel($addon) . '.');
    }

    /**
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    public function setBlocks(Site $site, string $addon, int $blocks, string $message): array
    {
        $blocks = max(0, min(self::MAX_BLOCKS, $blocks));
        // Extra visitors and storage top up the earlier per-site plan. A site on its owner's server has no allowance to extend.
        if (! $site->usesPerSitePlan() && $blocks > $this->blocks($site, $addon)) {
            return ['level' => 'error', 'message' => "{$site->name} runs without a visitor or storage allowance, so there is nothing to add."];
        }
        $site->update([$this->column($addon) => $blocks]);
        $synced = $this->syncStripeQuantity($site->fresh(['user']) ?? $site, $this->priceId($addon), $blocks);

        return $synced
            ? ['level' => 'success', 'message' => $message]
            : ['level' => 'warning', 'message' => $message . ' Stripe billing sync is pending.'];
    }

    /** Meilisearch is one flat-priced item on the earlier per-site plan. On a customer's own server it only uses the server's memory. */
    public function syncMeilisearch(Site $site): bool
    {
        $priceId = config('lifna.meilisearch.stripe_price_id');

        return $this->syncStripeQuantity(
            $site->fresh(['user']) ?? $site,
            is_string($priceId) && $priceId !== '' ? $priceId : null,
            $site->meilisearch_enabled && $site->usesPerSitePlan() ? 1 : 0,
        );
    }

    /** RabbitMQ is billed like Meilisearch: one flat-priced item while it's on. */
    public function syncRabbitmq(Site $site): bool
    {
        $priceId = config('lifna.rabbitmq.stripe_price_id');

        return $this->syncStripeQuantity(
            $site->fresh(['user']) ?? $site,
            is_string($priceId) && $priceId !== '' ? $priceId : null,
            $site->rabbitmq_enabled && $site->usesPerSitePlan() ? 1 : 0,
        );
    }

    public function blockLabel(string $addon): string
    {
        return $addon === self::STORAGE
            ? number_format(config()->integer('lifna.storage.block_mb') / 1024) . ' GB of storage'
            : number_format(config()->integer('lifna.visitors.block_size')) . ' visitors a month';
    }

    private function noun(string $addon): string
    {
        return $addon === self::STORAGE ? 'storage' : 'visitor';
    }

    private function column(string $addon): string
    {
        return $addon === self::STORAGE ? 'storage_addon_blocks' : 'visitor_addon_blocks';
    }

    private function priceId(string $addon): ?string
    {
        $priceId = config($addon === self::STORAGE ? 'lifna.storage.stripe_price_id' : 'lifna.visitors.stripe_price_id');

        return is_string($priceId) && $priceId !== '' ? $priceId : null;
    }

    private function syncStripeQuantity(Site $site, ?string $priceId, int $blocks): bool
    {
        $user = $site->user;
        if ($site->isBillingExempt() || $priceId === null || ! $user instanceof User || ! $user->subscribed('default')) {
            // Not configured yet, or no base subscription. The local count still
            // updates so the UI and admin see the intent.
            return true;
        }

        try {
            $subscription = $user->subscription('default');
            if ($subscription === null) {
                return true;
            }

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
