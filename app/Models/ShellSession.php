<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShellSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'environment_id', 'user_id', 'action_id', 'jti',
        'issued_at', 'connected_at', 'ended_at', 'duration_seconds',
        'close_reason', 'history_redacted',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'connected_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function environment()
    {
        return $this->belongsTo(Environment::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Action, $this> */
    public function action(): BelongsTo
    {
        return $this->belongsTo(Action::class);
    }
}
