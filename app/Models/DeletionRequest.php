<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeletionRequest extends Model
{
    protected $fillable = [
        'user_id', 'deletable_type', 'deletable_id', 'type',
        'status', 'reason', 'waiting_reason', 'scheduled_for', 'processed_at', 'processing_log',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function isWaiting(): bool
    {
        return $this->status === 'pending' && $this->waiting_reason !== null;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function deletable()
    {
        return $this->morphTo();
    }
}
