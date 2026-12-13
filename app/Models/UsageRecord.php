<?php

namespace App\Models;

use App\Services\UsageService;
use Illuminate\Database\Eloquent\Model;

class UsageRecord extends Model
{
    protected $fillable = [
        'site_id', 'environment_id', 'period',
        'visits', 'unique_visitors', 'db_size_bytes', 'files_size_bytes', 'search_size_bytes', 'bandwidth_bytes',
        'visits_warning', 'db_warning', 'files_warning', 'bandwidth_warning', 'storage_warning',
        'over_limit', 'recorded_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'visits_warning' => 'boolean',
            'unique_visitors' => 'integer',
            'db_warning' => 'boolean',
            'files_warning' => 'boolean',
            'bandwidth_warning' => 'boolean',
            'storage_warning' => 'boolean',
            'over_limit' => 'boolean',
            'recorded_at' => 'datetime',
        ];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function environment()
    {
        return $this->belongsTo(Environment::class);
    }

    public function getVisitsPercentAttribute(): float
    {
        $limit = $this->visitorAllowance();

        return $limit > 0 ? min(($this->visitorCountForLimit() / $limit) * 100, 999) : 0;
    }

    public function getBandwidthPercentAttribute(): float
    {
        $limit = config('lifna.usage_limits.bandwidth_mb') * 1024 * 1024;

        return $limit > 0 ? min(($this->bandwidth_bytes / $limit) * 100, 999) : 0;
    }

    public function hasAnyWarning(): bool
    {
        return $this->visits_warning || $this->storage_warning || $this->bandwidth_warning;
    }

    /** @return array<int, array{label: string, percent: float, used_label: string, limit_label: string, summary: string}> */
    public function activeLimitDetails(): array
    {
        return array_values(array_filter([
            $this->limitDetail('Visitors', (float) $this->visitorCountForLimit(), (float) $this->visitorAllowance(), (bool) $this->visits_warning),
            $this->limitDetail(
                'Storage',
                (float) ($this->db_size_bytes + $this->files_size_bytes),
                $this->storageQuotaBytes(),
                (bool) $this->storage_warning,
                'bytes',
            ),
            $this->limitDetail(
                'Bandwidth',
                (float) $this->bandwidth_bytes,
                $this->configFloat('lifna.usage_limits.bandwidth_mb') * 1024 * 1024,
                (bool) $this->bandwidth_warning,
                'bytes',
            ),
        ]));
    }

    /** @return array{label: string, percent: float, used_label: string, limit_label: string, summary: string}|null */
    private function limitDetail(string $label, float $used, float $limit, bool $warning, string $format = 'number'): ?array
    {
        $percent = $limit > 0 ? ($used / $limit) * 100 : 0;

        if (! $warning && $percent < 100) {
            return null;
        }

        $usedLabel = $format === 'bytes' ? $this->formatBytes($used) : number_format($used);
        $limitLabel = $format === 'bytes' ? $this->formatBytes($limit) : number_format($limit);

        return [
            'label' => $label,
            'percent' => min($percent, 999),
            'used_label' => $usedLabel,
            'limit_label' => $limitLabel,
            'summary' => sprintf('%s %s%% (%s / %s)', $label, number_format(min($percent, 999), 0), $usedLabel, $limitLabel),
        ];
    }

    private function storageQuotaBytes(): float
    {
        $site = $this->getRelationValue('site');
        if (! $site instanceof Site) {
            return 0.0;
        }

        return app(UsageService::class)->storageQuotaMb($site) * 1024.0 * 1024.0;
    }

    private function visitorAllowance(): int
    {
        $site = $this->getRelationValue('site');
        if (! $site instanceof Site) {
            return config()->integer('lifna.usage_limits.visits');
        }

        return app(UsageService::class)->visitorAllowance($site);
    }

    private function visitorCountForLimit(): int
    {
        return (int) ($this->unique_visitors ?? 0);
    }

    private function formatBytes(float $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / 1024 / 1024 / 1024, 1) . ' GB';
        }

        return number_format($bytes / 1024 / 1024, 1) . ' MB';
    }

    private function configFloat(string $key): float
    {
        $value = config($key);

        return is_numeric($value) ? (float) $value : 0.0;
    }
}
