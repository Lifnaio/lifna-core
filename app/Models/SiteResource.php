<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What a site's database and cache were last told they may use on one server. A site has one of each per
 * server, shared by its environments there.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property int $database_mb MariaDB's buffer pool
 * @property int $cache_mb
 * @property int $database_cpu_shares
 * @property \Illuminate\Support\Carbon $applied_at
 */
class SiteResource extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'server_id', 'database_mb', 'cache_mb', 'database_cpu_shares', 'applied_at'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'database_mb' => 'integer',
            'cache_mb' => 'integer',
            'database_cpu_shares' => 'integer',
            'applied_at' => 'datetime',
        ];
    }
}
