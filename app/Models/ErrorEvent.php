<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ErrorEvent extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['error_issue_id', 'user_hash', 'method', 'path', 'commit', 'created_at'];

    #[\Override]
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<ErrorIssue, $this> */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(ErrorIssue::class, 'error_issue_id');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, config()->integer('lifna.error_tracking.retention_days', 30))));
    }
}
