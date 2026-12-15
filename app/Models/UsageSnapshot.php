<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageSnapshot extends Model
{
    protected $fillable = [
        'site_id',
        'recorded_at',
        'db_size_bytes',
        'files_size_bytes',
        'search_size_bytes',
        'visits',
        'unique_visitors',
        'bandwidth_bytes',
        'cache_hit_ratio',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'db_size_bytes' => 'integer',
            'files_size_bytes' => 'integer',
            'search_size_bytes' => 'integer',
            'visits' => 'integer',
            'unique_visitors' => 'integer',
            'bandwidth_bytes' => 'integer',
            'cache_hit_ratio' => 'float',
        ];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
