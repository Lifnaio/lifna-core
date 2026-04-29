<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageRecord extends Model
{
    protected $fillable = [
        'site_id', 'environment_id', 'period',
        'visits', 'db_size_bytes', 'files_size_bytes', 'solr_size_bytes', 'bandwidth_bytes',
        'visits_warning', 'db_warning', 'files_warning', 'bandwidth_warning',
        'over_limit', 'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'visits_warning' => 'boolean',
            'db_warning' => 'boolean',
            'files_warning' => 'boolean',
            'bandwidth_warning' => 'boolean',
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
        $limit = config('lifna.usage_limits.visits');

        return $limit > 0 ? min(($this->visits / $limit) * 100, 999) : 0;
    }

    public function getDbPercentAttribute(): float
    {
        $limit = config('lifna.usage_limits.db_mb') * 1024 * 1024;

        return $limit > 0 ? min(($this->db_size_bytes / $limit) * 100, 999) : 0;
    }

    public function getFilesPercentAttribute(): float
    {
        $limit = config('lifna.usage_limits.files_mb') * 1024 * 1024;

        return $limit > 0 ? min(($this->files_size_bytes / $limit) * 100, 999) : 0;
    }

    public function getBandwidthPercentAttribute(): float
    {
        $limit = config('lifna.usage_limits.bandwidth_mb') * 1024 * 1024;

        return $limit > 0 ? min(($this->bandwidth_bytes / $limit) * 100, 999) : 0;
    }

    public function hasAnyWarning(): bool
    {
        return $this->visits_warning || $this->db_warning
            || $this->files_warning || $this->bandwidth_warning;
    }
}
