<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityAudit extends Model
{
    protected $fillable = ['site_id', 'commit_sha', 'status', 'result', 'failure', 'started_at', 'completed_at'];

    #[\Override]
    protected function casts(): array
    {
        return ['result' => 'array', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function advisoryCount(): int
    {
        $advisories = is_array($this->result) ? ($this->result['advisories'] ?? []) : [];

        return is_array($advisories) ? collect($advisories)->sum(fn (mixed $list): int => is_array($list) ? count($list) : 0) : 0;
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
