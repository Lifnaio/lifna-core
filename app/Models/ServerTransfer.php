<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A change of a server's owner: an offer waiting for someone's answer, or the record of a move that happened.
 *
 * @property int $id
 * @property int $server_id
 * @property int|null $from_workspace_id
 * @property int|null $to_workspace_id
 * @property int|null $requested_by
 * @property int|null $answered_by
 * @property string|null $recipient_email
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $answered_at
 * @property-read Server|null $server
 * @property-read Workspace|null $fromWorkspace
 * @property-read User|null $requester
 */
class ServerTransfer extends Model
{
    public const string PENDING = 'pending';

    public const string COMPLETED = 'completed';

    public const string DECLINED = 'declined';

    public const string CANCELLED = 'cancelled';

    protected $fillable = [
        'server_id', 'from_workspace_id', 'to_workspace_id', 'requested_by', 'answered_by',
        'recipient_email', 'token_hash', 'status', 'expires_at', 'answered_at',
    ];

    protected $hidden = ['token_hash'];

    #[\Override]
    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'answered_at' => 'datetime'];
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', self::PENDING)->where('expires_at', '>', now());
    }

    public static function findOpenByToken(string $token): ?self
    {
        return self::query()->open()->where('token_hash', hash('sha256', $token))->first();
    }

    public function isFor(User $user): bool
    {
        return $this->recipient_email !== null && mb_strtolower($user->email) === $this->recipient_email;
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Workspace, $this> */
    public function fromWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'from_workspace_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
