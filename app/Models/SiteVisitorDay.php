<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $site_id
 * @property \Illuminate\Support\Carbon $date
 * @property int $unique_visitors
 * @property int $page_views
 * @property int $requests
 * @property int $bandwidth_bytes
 * @property \Illuminate\Support\Carbon|null $synced_at
 */
class SiteVisitorDay extends Model
{
    protected $fillable = [
        'site_id',
        'date',
        'unique_visitors',
        'page_views',
        'requests',
        'bandwidth_bytes',
        'synced_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'unique_visitors' => 'integer',
            'page_views' => 'integer',
            'requests' => 'integer',
            'bandwidth_bytes' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
