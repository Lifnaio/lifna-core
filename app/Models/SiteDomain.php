<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SiteDomain extends Model
{
    /** @use HasFactory<\Database\Factories\SiteDomainFactory> */
    use HasFactory;

    protected $fillable = [
        'site_id',
        'domain',
        'is_primary',
        'verified',
        'domain_status',
        'ssl_status',
        'last_checked_at',
        'check_error',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'verified' => 'boolean',
            'last_checked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
