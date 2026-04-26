<?php

namespace App\Services;

use App\Models\Site;
use App\Models\UsageRecord;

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

        // MVP: simulate usage data; replace with real collection from nginx logs / DB queries
        $usage = $this->getMockUsage($site);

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
            'bandwidth_mb' => rand(1000, 110000) / 10,
        ];
    }
}
