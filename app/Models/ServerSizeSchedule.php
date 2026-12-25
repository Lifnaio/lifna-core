<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SizeScheduleStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One planned spell at a bigger size: when the server goes up, and when it comes back down.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $user_id
 * @property string $to_server_type
 * @property string $from_server_type
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon $ends_at
 * @property string $timezone
 * @property int $extra_pence
 * @property SizeScheduleStatus $status
 * @property string|null $note
 * @property \Illuminate\Support\Carbon|null $warned_at
 * @property \Illuminate\Support\Carbon|null $delay_notified_at
 * @property-read Server $server
 * @property-read User|null $user
 */
class ServerSizeSchedule extends Model
{
    protected $fillable = [
        'server_id', 'user_id', 'to_server_type', 'from_server_type', 'starts_at', 'ends_at', 'timezone',
        'extra_pence', 'status', 'note', 'warned_at', 'delay_notified_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'extra_pence' => 'integer',
            'status' => SizeScheduleStatus::class,
            'warned_at' => 'datetime',
            'delay_notified_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<ServerSizeSchedule>  $query
     * @return Builder<ServerSizeSchedule>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', SizeScheduleStatus::open());
    }

    /**
     * @param  Builder<ServerSizeSchedule>  $query
     * @return Builder<ServerSizeSchedule>
     */
    public function scopeUnderWay(Builder $query): Builder
    {
        return $query->whereIn('status', SizeScheduleStatus::underWay());
    }

    /** Moves to a new status only from the expected one, so a cancel and the scheduler can't both win. */
    public function claim(SizeScheduleStatus $from, SizeScheduleStatus $to): bool
    {
        $claimed = self::query()->whereKey($this->id)->where('status', $from)->update(['status' => $to, 'updated_at' => now()]) === 1;
        $this->refresh();

        return $claimed;
    }

    public function startsLabel(): string
    {
        return $this->starts_at->copy()->timezone($this->timezone)->format('D j M Y, H:i');
    }

    public function endsLabel(): string
    {
        return $this->ends_at->copy()->timezone($this->timezone)->format('D j M Y, H:i');
    }

    public function zoneLabel(): string
    {
        return str_replace('_', ' ', $this->timezone);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
