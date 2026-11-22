<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PilotValidationResult extends Model
{
    protected $fillable = [
        'pilot_task_id', 'type', 'name', 'status', 'required', 'output', 'reference_url', 'started_at', 'completed_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return ['required' => 'boolean', 'started_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    /** @return BelongsTo<PilotTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(PilotTask::class);
    }
}
