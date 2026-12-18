<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityAudit extends Model
{
    protected $fillable = ['site_id', 'commit_sha', 'status', 'result', 'javascript_result', 'javascript_failure', 'failure', 'started_at', 'completed_at'];

    #[\Override]
    protected function casts(): array
    {
        return ['result' => 'array', 'javascript_result' => 'array', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function advisoryCount(): int
    {
        $result = $this->getAttribute('result');
        $advisories = is_array($result) && is_array($result['advisories'] ?? null) ? $result['advisories'] : [];

        $count = 0;
        foreach ($advisories as $list) {
            $count += is_array($list) ? count($list) : 0;
        }

        return $count;
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return HasMany<SecurityFinding, $this> */
    public function findings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class);
    }
}
