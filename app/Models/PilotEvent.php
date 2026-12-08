<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PilotEvent extends Model
{
    protected $fillable = ['site_id', 'pilot_task_id', 'type', 'status', 'message', 'metadata'];

    #[\Override]
    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    /** @return Attribute<string, string> */
    protected function message(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => mb_substr($value, 0, 10000));
    }

    /** @return BelongsTo<PilotTask, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(PilotTask::class, 'pilot_task_id');
    }
}
