<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageRecord;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class UsageService
{
    private array $limits;

    private float $warnThreshold;

    private float $limitThreshold;

    public function __construct()
    {
        $this->limits = config('lifna.usage_limits');
        $this->warnThreshold = config('lifna.warning_threshold', 0.80);
        $this->limitThreshold = config('lifna.overlimit_threshold', 1.00);
    }

    public function collectUsage(Site $site): UsageRecord
    {
        $period = now()->format('Y-m');

        // Real provisioning → measure actual disk via docker exec.
        // Mock provisioning (tests) → fall back to deterministic mock numbers.
        $usage = config('lifna.provisioning_driver') === 'real'
            ? $this->measureRealUsage($site)
            : $this->getMockUsage($site);

        $visitsPct = $this->percent($usage['visits'], $this->limits['visits']);
        $dbPct = $this->percent($usage['db_mb'] * 1024 * 1024, $this->limits['db_mb'] * 1024 * 1024);
        $filesPct = $this->percent($usage['files_mb'] * 1024 * 1024, $this->limits['files_mb'] * 1024 * 1024);
        $bwPct = $this->percent($usage['bandwidth_mb'] * 1024 * 1024, $this->limits['bandwidth_mb'] * 1024 * 1024);

        $overLimit = $visitsPct >= $this->limitThreshold
            || $dbPct >= $this->limitThreshold
            || $filesPct >= $this->limitThreshold
            || $bwPct >= $this->limitThreshold;

        $record = UsageRecord::updateOrCreate(
            ['site_id' => $site->id, 'period' => $period],
            [
                'visits' => $usage['visits'],
                'db_size_bytes' => (int) ($usage['db_mb'] * 1024 * 1024),
                'files_size_bytes' => (int) ($usage['files_mb'] * 1024 * 1024),
                'solr_size_bytes' => (int) (($usage['solr_mb'] ?? 0) * 1024 * 1024),
                'bandwidth_bytes' => (int) ($usage['bandwidth_mb'] * 1024 * 1024),
                'visits_warning' => $visitsPct >= $this->warnThreshold,
                'db_warning' => $dbPct >= $this->warnThreshold,
                'files_warning' => $filesPct >= $this->warnThreshold,
                'bandwidth_warning' => $bwPct >= $this->warnThreshold,
                'over_limit' => $overLimit,
                'recorded_at' => now(),
            ],
        );

        if ($overLimit && $site->status === 'active') {
            $site->update(['status' => 'billing_required']);
        }

        // Email the owner once on entering warning OR over-limit (idempotent: track on the record)
        if ($site->user && ($record->wasChanged('over_limit') || $record->wasRecentlyCreated)) {
            $anyWarning = $record->visits_warning || $record->db_warning || $record->files_warning || $record->bandwidth_warning;
            if ($overLimit || $anyWarning) {
                $site->user->notify(new \App\Notifications\UsageOverLimitNotification($record, isWarning: ! $overLimit));
            }
        }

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
                'solr_size_bytes' => (int) (($usage['solr_mb'] ?? 0) * 1024 * 1024),
                'visits' => $usage['visits'],
                'bandwidth_bytes' => (int) ($usage['bandwidth_mb'] * 1024 * 1024),
            ],
        );

        return $record;
    }

    private function percent(float $used, float $limit): float
    {
        if ($limit <= 0) {
            return 0;
        }

        return $used / $limit;
    }

    private function getMockUsage(Site $site): array
    {
        // Seed deterministically from site ID for consistent mock data
        srand($site->id + (int) date('Ym'));

        return [
            'visits' => rand(1000, 22000),
            'db_mb' => rand(50, 1100) / 10,
            'files_mb' => rand(100, 11000) / 10,
            'solr_mb' => $site->solr_enabled && $site->solr_addon_active ? rand(50, 800) / 10 : 0,
            'bandwidth_mb' => rand(1000, 110000) / 10,
        ];
    }

    /**
     * Measure real disk usage by `docker exec`-ing into each env's runner container
     * and summing `du -sb` on the DB file (or MariaDB DB) + the public files dir.
     *
     * Returns the same shape as getMockUsage so collectUsage doesn't have to branch.
     * Bandwidth + visits aren't measured here yet (need nginx access logs); they
     * default to 0 and remain a follow-up.
     */
    private function measureRealUsage(Site $site): array
    {
        $dbBytes = 0;
        $filesBytes = 0;

        foreach ($site->environments()->whereNotNull('server_path')->get() as $env) {
            $filesBytes += $this->dockerDuBytes($env, '/var/www/html/web/sites/default/files');

            if ($site->usesMariadb() && $env->db_name) {
                $dbBytes += $this->mariadbSizeBytes($site, $env);
            } else {
                // SQLite — single file at /var/www/html/db/drupal.sqlite.
                $dbBytes += $this->dockerDuBytes($env, '/var/www/html/db');
            }
        }

        // Solr addon — index lives in the per-site sidecar's filesystem.
        // Measured separately so the storage card can show it for visibility
        // without folding it into the included quota (the £8/mo addon fee
        // covers the index disk; we don't want the quota meter to surprise
        // users by ticking up faster when they enable Solr).
        $solrBytes = $this->solrIndexBytes($site);

        return [
            'visits' => 0,                                         // TODO: parse nginx access logs
            'db_mb' => $dbBytes / 1024 / 1024,
            'files_mb' => $filesBytes / 1024 / 1024,
            'solr_mb' => $solrBytes / 1024 / 1024,
            'bandwidth_mb' => 0,                                   // TODO: parse nginx access logs
        ];
    }

    /**
     * du -sb the Solr container's data dir. Returns 0 when Solr isn't
     * enabled, the addon isn't active, or the container isn't running yet.
     */
    private function solrIndexBytes(Site $site): int
    {
        if (! $site->solr_enabled || ! $site->solr_addon_active) {
            return 0;
        }

        $container = 'lifna-' . $site->slug . '-solr';
        $proc = new Process([
            config('lifna.docker.binary'), 'exec', $container,
            'du', '-sb', '/var/solr/data',
        ]);
        $proc->setTimeout(15);
        try {
            $proc->run();
        } catch (\Throwable $e) {
            return 0;
        }
        if (! $proc->isSuccessful()) {
            return 0;
        }

        $output = trim($proc->getOutput());
        $first = strtok($output, "\t ");

        return is_numeric($first) ? (int) $first : 0;
    }

    private function dockerDuBytes(Environment $env, string $path): int
    {
        $container = 'lifna-' . $env->site->slug . '-' . $env->slug;
        $proc = new Process([
            config('lifna.docker.binary'), 'exec', $container,
            'sh', '-c', "du -sb {$path} 2>/dev/null | awk '{print \$1}'",
        ]);
        $proc->setTimeout(15);
        try {
            $proc->run();
        } catch (\Throwable $e) {
            Log::info('du failed', ['env' => $env->slug, 'path' => $path, 'error' => $e->getMessage()]);

            return 0;
        }

        return (int) trim($proc->getOutput());
    }

    private function mariadbSizeBytes(Site $site, Environment $env): int
    {
        $sidecar = 'lifna-' . $site->slug . '-db';
        $rootPwd = $site->getDbRootPasswordDecrypted();
        $sql = sprintf(
            'SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = %s;',
            "'" . str_replace("'", "''", $env->db_name) . "'",
        );
        $proc = new Process([
            config('lifna.docker.binary'), 'exec', $sidecar,
            'mariadb', '-uroot', "-p{$rootPwd}", '-N', '-B', '-e', $sql,
        ]);
        $proc->setTimeout(10);
        try {
            $proc->run();
        } catch (\Throwable $e) {
            return 0;
        }

        return (int) trim($proc->getOutput());
    }

    /**
     * Total storage allowance for $site in MB: base + purchased addon blocks.
     */
    public function storageQuotaMb(Site $site): int
    {
        return (int) config('lifna.storage.included_mb')
            + ($site->storage_addon_blocks * (int) config('lifna.storage.block_mb'));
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

    /**
     * @return array{used_mb: float, db_mb: float, files_mb: float, solr_mb: float, quota_mb: int, included_mb: int, addon_blocks: int, addon_mb: int, percent: float, db_percent: float, files_percent: float, soft_warn: bool, hard_block: bool, recorded_at: ?\Carbon\Carbon}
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
        if (config('lifna.provisioning_driver') === 'real') {
            $record = $site->currentUsage;
            if (! $record) {
                try {
                    $this->collectUsage($site);
                    $site->load('currentUsage');
                } catch (\Throwable $e) {
                    Log::info('Lazy collectUsage failed', ['site' => $site->slug, 'error' => $e->getMessage()]);
                }
            } elseif ($record->recorded_at && $record->recorded_at->lt(now()->subHour())) {
                \App\Jobs\CollectUsageJob::dispatch($site)->onQueue('usage');
            }
        }
        $record = $site->currentUsage;
        $dbMb = $record ? $record->db_size_bytes / 1024 / 1024 : 0.0;
        $filesMb = $record ? $record->files_size_bytes / 1024 / 1024 : 0.0;
        $solrMb = $record ? ($record->solr_size_bytes ?? 0) / 1024 / 1024 : 0.0;
        // Solr is intentionally excluded from $used — it's an addon, billed
        // separately, and the quota meter shouldn't tick up when a customer
        // enables Solr. Surfaced informationally below the meter.
        $used = $dbMb + $filesMb;
        $quota = $this->storageQuotaMb($site);
        $pct = $quota > 0 ? $used / $quota : 0;

        return [
            'used_mb' => round($used, 1),
            'db_mb' => round($dbMb, 1),
            'files_mb' => round($filesMb, 1),
            'solr_mb' => round($solrMb, 1),
            'quota_mb' => $quota,
            'included_mb' => (int) config('lifna.storage.included_mb'),
            'addon_blocks' => (int) $site->storage_addon_blocks,
            'addon_mb' => (int) $site->storage_addon_blocks * (int) config('lifna.storage.block_mb'),
            'percent' => $pct,
            'db_percent' => $quota > 0 ? $dbMb / $quota : 0,
            'files_percent' => $quota > 0 ? $filesMb / $quota : 0,
            'soft_warn' => $pct >= (float) config('lifna.storage.soft_warn_at', 0.8),
            'hard_block' => $pct >= (float) config('lifna.storage.hard_block_at', 1.1),
            'recorded_at' => $record?->recorded_at,
        ];
    }
}
