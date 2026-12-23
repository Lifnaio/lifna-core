<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Remembers that a person was told about an incident, so they are told once. It never decides whether the incident still
 * exists: that is worked out afresh each time.
 *
 * @property int $id
 * @property int $user_id
 * @property string $incident_key
 * @property \Illuminate\Support\Carbon $first_seen_at
 * @property \Illuminate\Support\Carbon|null $notified_at
 * @property \Illuminate\Support\Carbon|null $resolved_at
 */
class NotifiedIncident extends Model
{
    public $timestamps = false;

    protected $fillable = ['user_id', 'incident_key', 'first_seen_at', 'notified_at', 'resolved_at'];

    #[\Override]
    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'notified_at' => 'datetime', 'resolved_at' => 'datetime'];
    }
}
