<?php

namespace App\Services;

use App\Jobs\CollectUsageJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\User;
use App\Notifications\StorageUsageThresholdNotification;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class UsageService
{
    private array $limits;

    private readonly float $warnThreshold;

    private readonly float $limitThreshold;

    public function __construct(
        private readonly BunnyCdnService $bunnyCdn,
        private readonly BillingService $billing,
        private readonly VisitorCountService $visitorCounts,
        private readonly SiteProvisioningService $provisioner,
    ) {
        $this->limits = config('lifna.usage_limits');
        $this->warnThreshold = config('lifna.warning_threshold', 0.80);
        $this->limitThreshold = config('lifna.overlimit_threshold', 1.00);
    }

    public function collectUsage(Site $site): UsageRecord
    {
        $period = now()->format('Y-m');

        $usage = $this->isSimulated($site) ? $this->getMockUsage($site) : $this->measureRealUsage($site);

        // Plans are sold on visitors, never CDN requests: one page view pulls
        // dozens of assets, so requests would put every site over its allowance.
        $visitorCount = $usage['unique_visitors'] ?? 0;
        $visitsPct = $this->percent($visitorCount, $this->visitorAllowance($site));
        // Database and files share one allowance (included + add-on blocks),
        // the same number the storage card and add-on purchases use.
        $storagePct = $this->percent($usage['db_mb'] + $usage['files_mb'], $this->storageQuotaMb($site));
        $bwPct = $this->percent($usage['bandwidth_mb'] * 1024 * 1024, $this->limits['bandwidth_mb'] * 1024 * 1024);

        // The allowances belong to the earlier per-site plan. A site on its owner's server is limited by that
        // server's capacity, which has its own checks.
        if ($this->isWithoutAllowances($site)) {
            $visitsPct = $storagePct = $bwPct = 0.0;
        }

        $overLimit = $visitsPct >= $this->limitThreshold
            || $storagePct >= $this->limitThreshold
            || $bwPct >= $this->limitThreshold;

        $record = UsageRecord::updateOrCreate(
            ['site_id' => $site->id, 'period' => $period],
            [
                'visits' => $usage['visits'],
                'unique_visitors' => $usage['unique_visitors'],
                'db_size_bytes' => (int) ($usage['db_mb'] * 1024 * 1024),
                'files_size_bytes' => (int) ($usage['files_mb'] * 1024 * 1024),
                'search_size_bytes' => (int) ($usage['search_bytes'] ?? 0),
                'bandwidth_bytes' => (int) ($usage['bandwidth_mb'] * 1024 * 1024),
                'visits_warning' => $visitsPct >= $this->warnThreshold,
                'db_warning' => false,
                'files_warning' => false,
                'storage_warning' => $storagePct >= $this->warnThreshold,
                'bandwidth_warning' => $bwPct >= $this->warnThreshold,
                'over_limit' => $overLimit,
                'recorded_at' => now(),
            ],
        );

        if (! $this->billing->syncCdnOverageUsage($site->fresh(['currentUsage', 'user']))) {
            Log::info('Bunny CDN overage sync failed', ['site' => $site->slug]);
        }

        // Email the owner once on entering warning OR over-limit (idempotent: track on the record)
        $user = $site->user;
        if ($user instanceof User && ($record->wasChanged('over_limit') || $record->wasRecentlyCreated)) {
            $anyWarning = $record->hasAnyWarning();
            if ($overLimit || $anyWarning) {
                $user->notify(new \App\Notifications\UsageOverLimitNotification($record, isWarning: ! $overLimit));
            }
        }

        $this->notifyStorageThresholds($site, $record);

        // Append a time-series snapshot for the usage page charts. One row
        // per site per day: an existing snapshot for today gets overwritten
        // (so a manual Refresh click doesn't multiply rows), but past days
        // remain immutable history.
        \App\Models\UsageSnapshot::updateOrCreate(
            [
                'site_id' => $site->id,
                'recorded_at' => now()->startOfDay(),
            ],
            [
                'db_size_bytes' => (int) ($usage['db_mb'] * 1024 * 1024),
                'files_size_bytes' => (int) ($usage['files_mb'] * 1024 * 1024),
                'search_size_bytes' => (int) ($usage['search_bytes'] ?? 0),
                'visits' => $usage['visits'],
                'unique_visitors' => $usage['unique_visitors'],
                'bandwidth_bytes' => (int) ($usage['bandwidth_mb'] * 1024 * 1024),
                'cache_hit_ratio' => $usage['cache_hit_ratio'],
            ],
        );

        return $record;
    }

    /**
     * Made-up numbers are for tests, demos and local work only. A live install left on the mock driver, or
     * one whose sites run on Pods, measures for real: invented visitors must never reach a customer or a bill.
     */
    private function isSimulated(Site $site): bool
    {
        if (DemoMode::enabled()) {
            return true;
        }

        return config('lifna.provisioning_driver') !== 'real' && ! app()->isProduction() && ! $site->runsOnPods();
    }

    public function isWithoutAllowances(Site $site): bool
    {
        if ($site->isServerBilled()) {
            return true;
        }

        if ($site->isDedicated()) {
            return true;
        }

        return $site->runsOnOwnServer();
    }

    private function percent(float $used, float $limit): float
    {
        if ($limit <= 0) {
            return 0;
        }

        return $used / $limit;
    }

    public function notifyStorageThresholds(Site $site, UsageRecord $record): void
    {
        $site->loadMissing('user');
        if ($this->isWithoutAllowances($site)) {
            return;
        }

        $quotaMb = $this->storageQuotaMb($site);
        if ($quotaMb <= 0) {
            return;
        }

        $usedMb = ($record->db_size_bytes + $record->files_size_bytes) / 1024 / 1024;
        $level = $this->storageAlertLevel($usedMb / $quotaMb);
        $previousLevel = (int) ($site->storage_alert_level ?? 0);

        $user = $site->user;
        if ($level > $previousLevel && $user instanceof User) {
            $user->notify(new StorageUsageThresholdNotification($site, $level, $usedMb, $quotaMb));
        }

        if ($level !== $previousLevel) {
            $site->forceFill(['storage_alert_level' => $level])->save();
        }
    }

    private function storageAlertLevel(float $percent): int
    {
        return match (true) {
            $percent >= 1.0 => 100,
            $percent >= 0.9 => 90,
            $percent >= 0.8 => 80,
            default => 0,
        };
    }

    private function getMockUsage(Site $site): array
    {
        // Seed deterministically from site ID for consistent mock data
        mt_srand($site->id + (int) date('Ym'));

        return [
            'visits' => random_int(1000, 22000),
            'db_mb' => random_int(50, 1100) / 10,
            'files_mb' => random_int(100, 11000) / 10,
            'bandwidth_mb' => random_int(1000, 110000) / 10,
            'cache_hit_ratio' => null,
            'unique_visitors' => random_int(500, 22000),
        ];
    }

    /**
     * Measure real disk usage inside each env's runner container. Traffic comes from Bunny when
     * a pull zone is attached, otherwise from the production container's own web server log.
     */
    private function measureRealUsage(Site $site): array
    {
        $dbBytes = 0;
        $filesBytes = 0;
        $searchBytes = 0;
        $traffic = $this->measureTrafficUsage($site);
        // What Production could not report keeps its last measured size rather than dropping to zero.
        $last = \App\Models\UsageSnapshot::where('site_id', $site->id)->latest('recorded_at')->first();
        $keepDb = $keepFiles = false;

        foreach ($site->environments()->whereNotNull('server_path')->get() as $env) {
            if (! $env instanceof Environment) {
                continue;
            }
            // Imported sites can keep Drupal somewhere other than web/, such as public_html/.
            $docroot = filled($env->drupal_docroot) ? rtrim((string) $env->drupal_docroot, '/') : '/var/www/html/web';
            $files = $this->duBytes($env, $docroot . '/sites/default/files');
            if ($site->meilisearch_enabled) {
                $searchBytes += $this->meilisearchSizeBytes($env);
            }

            // SQLite is a single file at /var/www/html/db/drupal.sqlite.
            $db = $site->usesMariadb() && $env->db_name
                ? $this->mariadbSizeBytes($env)
                : $this->duBytes($env, '/var/www/html/db');

            $filesBytes += $files ?? 0;
            $dbBytes += $db ?? 0;
            if ($env->type === 'production') {
                $keepFiles = $files === null;
                $keepDb = $db === null;
            }
        }
        if ($keepFiles) {
            $filesBytes = (int) $last?->files_size_bytes;
        }
        if ($keepDb) {
            $dbBytes = (int) $last?->db_size_bytes;
        }

        return [
            'visits' => $traffic['visits'],
            'unique_visitors' => $traffic['unique_visitors'],
            'db_mb' => $dbBytes / 1024 / 1024,
            'files_mb' => $filesBytes / 1024 / 1024,
            'search_bytes' => $searchBytes,
            'bandwidth_mb' => $traffic['bandwidth_mb'],
            'cache_hit_ratio' => $traffic['cache_hit_ratio'],
        ];
    }

    /**
     * @return array{visits: int, unique_visitors: int|null, bandwidth_mb: float, cache_hit_ratio: float|null}
     */
    private function measureTrafficUsage(Site $site): array
    {
        if ($site->hasBunnyCdn() && $this->bunnyCdn->configured()) {
            try {
                $usage = $this->bunnyCdn->usage($site, now()->startOfMonth(), now());
                $site->update([
                    'bunny_last_synced_at' => now(),
                    'bunny_last_error' => $this->visitorCounts->syncRecentDays($site),
                ]);

                return [
                    'visits' => $usage['visits'],
                    'unique_visitors' => $this->visitorCounts->monthlyVisitors($site),
                    'bandwidth_mb' => $usage['bandwidth_bytes'] / 1024 / 1024,
                    'cache_hit_ratio' => $usage['cache_hit_ratio'],
                ];
            } catch (\Throwable $e) {
                $site->update(['bunny_last_error' => $e->getMessage()]);
                Log::info('Bunny usage lookup failed', ['site' => $site->slug, 'error' => $e->getMessage()]);
            }
        }

        if (! $site->hasBunnyCdn()) {
            $this->visitorCounts->syncOriginDays($site);
            $traffic = $this->visitorCounts->monthlyTraffic($site);
            if ($traffic !== null) {
                return [
                    'visits' => $traffic['page_views'],
                    'unique_visitors' => $this->visitorCounts->monthlyVisitors($site),
                    'bandwidth_mb' => $traffic['bandwidth_bytes'] / 1024 / 1024,
                    'cache_hit_ratio' => null,
                ];
            }
        }

        /** @var UsageRecord|null $current */
        $current = $site->usageRecords()
            ->where('period', now()->format('Y-m'))
            ->first();
        // Visitors are always added up from counted days, so a figure with no day behind it was made up while
        // the install ran on the mock driver, and the visits and bandwidth beside it were too.
        if ($current?->unique_visitors !== null && $this->visitorCounts->monthlyVisitors($site) === null) {
            $current = null;
        }
        $visits = (int) ($current?->visits ?? 0);

        return [
            'visits' => $visits,
            'unique_visitors' => $current?->unique_visitors,
            'bandwidth_mb' => $current ? $current->bandwidth_bytes / 1024 / 1024 : 0.0,
            'cache_hit_ratio' => null,
        ];
    }

    private function duBytes(Environment $env, string $path): ?int
    {
        // One unreachable environment (its Pod is offline, or it was never moved off a host with
        // local Docker) must not lose the traffic and the other environments' figures.
        try {
            $run = $this->provisioner->runUsageCommand($env, ['du', '-sb', $path]);
        } catch (\Throwable $e) {
            $run = ['success' => false, 'output' => $e->getMessage()];
        }
        if (! $run['success'] || preg_match('/^(\d+)\s/', $run['output'], $m) !== 1) {
            Log::info('du failed', ['env' => $env->slug, 'path' => $path, 'output' => mb_substr($run['output'], 0, 500)]);

            return null;
        }

        return (int) $m[1];
    }

    /** The Meilisearch image is Alpine, and busybox du is only sure to have -k. */
    private function meilisearchSizeBytes(Environment $env): int
    {
        // Only reachable through the host's own Docker; Pods don't expose the sidecar yet.
        if (! LocalDocker::enabled()) {
            return 0;
        }

        $proc = new Process([
            LocalDocker::binary(), 'exec', app(SiteProvisioningService::class)->meilisearchContainerNameFor($env),
            'sh', '-c', "du -sk /meili_data 2>/dev/null | awk '{print \$1}'",
        ]);
        $proc->setTimeout(15);
        try {
            $proc->run();
        } catch (\Throwable) {
            return 0;
        }

        return (int) trim($proc->getOutput()) * 1024;
    }

    /** Asked as the site's own database user, so no root credential leaves Core. */
    private function mariadbSizeBytes(Environment $env): ?int
    {
        try {
            $run = $this->provisioner->runSqlOnDrupalDb(
                $env,
                "SELECT COALESCE(SUM(data_length + index_length), 0) AS lifna_bytes FROM information_schema.tables WHERE table_schema = DATABASE();\n",
            );
        } catch (\Throwable $e) {
            $run = ['success' => false, 'output' => $e->getMessage()];
        }
        if (! $run['success'] || preg_match_all('/^\s*(\d+)\s*$/m', (string) $run['output'], $m) < 1) {
            Log::info('Database size lookup failed', ['env' => $env->slug, 'output' => mb_substr((string) $run['output'], 0, 500)]);

            return null;
        }

        return (int) end($m[1]);
    }

    /**
     * Total storage allowance for $site in MB: base + purchased addon blocks.
     */
    public function storageQuotaMb(Site $site): int
    {
        return (int) config('lifna.storage.included_mb')
            + ($site->storage_addon_blocks * (int) config('lifna.storage.block_mb'));
    }

    public function visitorAllowance(Site $site): int
    {
        return config()->integer('lifna.usage_limits.visits')
            + ((int) $site->visitor_addon_blocks * config()->integer('lifna.visitors.block_size'));
    }

    /**
     * @return array{used: int|null, allowance: int, included: int, addon_blocks: int, block_size: int, block_price_pence: int, addon_price_pence: int}
     */
    public function visitorStatus(Site $site): array
    {
        $blocks = (int) $site->visitor_addon_blocks;
        $record = $site->currentUsage;
        $used = $record instanceof UsageRecord ? $record->unique_visitors : null;

        return [
            'used' => $used === null ? null : (int) $used,
            'allowance' => $this->visitorAllowance($site),
            'included' => config()->integer('lifna.usage_limits.visits'),
            'addon_blocks' => $blocks,
            'block_size' => config()->integer('lifna.visitors.block_size'),
            'block_price_pence' => config()->integer('lifna.visitors.block_price_pence'),
            'addon_price_pence' => $blocks * config()->integer('lifna.visitors.block_price_pence'),
        ];
    }

    /**
     * Current storage usage in MB (db + files), from the latest UsageRecord.
     */
    public function storageUsedMb(Site $site): float
    {
        $record = $site->currentUsage;
        if (! $record) {
            return 0.0;
        }

        return ($record->db_size_bytes + $record->files_size_bytes) / 1024 / 1024;
    }

    /** Queues a new measurement when the last is over an hour old, so a page view keeps figures moving even if the hourly task doesn't run. */
    public function refreshIfStale(Site $site): void
    {
        if ($this->isSimulated($site)) {
            return;
        }

        $measuredAt = $site->currentUsage?->recorded_at;
        if ($measuredAt !== null && $measuredAt->gte(now()->subHour())) {
            return;
        }

        if (Cache::add("usage-refresh:{$site->id}", true, now()->addMinutes(15))) {
            CollectUsageJob::dispatch($site)->onQueue('usage');
        }
    }

    /**
     * @return array{used_mb: float, db_mb: float, files_mb: float, quota_mb: int, included_mb: int, addon_blocks: int, addon_mb: int, block_mb: int, block_price_pence: int, addon_price_pence: int, percent: float, db_percent: float, files_percent: float, soft_warn: bool, hard_block: bool, recorded_at: ?\Carbon\Carbon}
     */
    public function storageStatus(Site $site): array
    {
        // Lazy-collect strategy:
        //   - No record yet  → measure synchronously so the user sees real numbers
        //                       on first view (otherwise the panel would show 0 MB
        //                       until the hourly schedule fires).
        //   - Record > 1 hr  → queue an async refresh so this page render isn't
        //                       blocked. Next view (or the hourly cron, whichever
        //                       fires first) picks up the fresher number.
        if (! $this->isSimulated($site)) {
            $record = $site->currentUsage;
            // A Pod answers through a job queue, which is too slow to hold a page for.
            if (! $record && ! $site->runsOnPods()) {
                try {
                    $this->collectUsage($site);
                    $site->load('currentUsage');
                } catch (\Throwable $e) {
                    Log::info('Lazy collectUsage failed', ['site' => $site->slug, 'error' => $e->getMessage()]);
                }
            } else {
                $this->refreshIfStale($site);
            }
        }
        $record = $site->currentUsage;
        $dbMb = $record ? $record->db_size_bytes / 1024 / 1024 : 0.0;
        $filesMb = $record ? $record->files_size_bytes / 1024 / 1024 : 0.0;
        $used = $dbMb + $filesMb;
        $quota = $this->storageQuotaMb($site);
        $pct = $quota > 0 ? $used / $quota : 0;

        return [
            'used_mb' => round($used, 1),
            'db_mb' => round($dbMb, 1),
            'files_mb' => round($filesMb, 1),
            'quota_mb' => $quota,
            'included_mb' => (int) config('lifna.storage.included_mb'),
            'addon_blocks' => (int) $site->storage_addon_blocks,
            'addon_mb' => (int) $site->storage_addon_blocks * (int) config('lifna.storage.block_mb'),
            'block_mb' => config()->integer('lifna.storage.block_mb'),
            'block_price_pence' => config()->integer('lifna.storage.block_price_pence'),
            'addon_price_pence' => (int) $site->storage_addon_blocks * config()->integer('lifna.storage.block_price_pence'),
            'percent' => $pct,
            'db_percent' => $quota > 0 ? $dbMb / $quota : 0,
            'files_percent' => $quota > 0 ? $filesMb / $quota : 0,
            'soft_warn' => $pct >= (float) config('lifna.storage.soft_warn_at', 0.8),
            'hard_block' => $pct >= (float) config('lifna.storage.hard_block_at', 1.1),
            'recorded_at' => $record?->recorded_at,
        ];
    }
}
