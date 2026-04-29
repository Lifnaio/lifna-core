<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UsageSnapshot extends Model
{
    protected $fillable = [
        'site_id',
        'recorded_at',
        'db_size_bytes',
        'files_size_bytes',
        'solr_size_bytes',
        'visits',
        'bandwidth_bytes',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'db_size_bytes' => 'integer',
            'files_size_bytes' => 'integer',
            'solr_size_bytes' => 'integer',
            'visits' => 'integer',
            'bandwidth_bytes' => 'integer',
        ];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }
}
