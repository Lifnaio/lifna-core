<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SecurityFinding extends Model
{
    protected $fillable = [
        'site_id', 'security_audit_id', 'package', 'advisory_id', 'title', 'affected_versions', 'cve',
        'severity', 'installed_version', 'fixed_version', 'advisory_url', 'status', 'detected_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return ['detected_at' => 'datetime'];
    }

    /** @return BelongsTo<SecurityAudit, $this> */
    public function audit(): BelongsTo
    {
        return $this->belongsTo(SecurityAudit::class, 'security_audit_id');
    }

    /** @return HasOne<PilotTask, $this> */
    public function task(): HasOne
    {
        return $this->hasOne(PilotTask::class);
    }
}
