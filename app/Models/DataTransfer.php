<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One copy of an environment's data on its way to or from a developer's machine.
 *
 * @property int $id
 * @property string $ulid
 * @property int $site_id
 * @property int $environment_id
 * @property int|null $user_id
 * @property int|null $action_id
 * @property int|null $backup_id
 * @property string $direction
 * @property string $status
 * @property string|null $stage
 * @property string $disk
 * @property array<string, array{path: string, bytes?: int, sha256?: string, upload_id?: string|null}> $archives
 * @property bool $scrubbed
 * @property string|null $error
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $archives_deleted_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read Site $site
 * @property-read Environment $environment
 * @property-read User|null $user
 * @property-read Action|null $action
 * @property-read Backup|null $backup
 */
class DataTransfer extends Model
{
    use HasUlids;

    public const string PUSH = 'push';

    public const string PULL = 'pull';

    protected $fillable = [
        'site_id', 'environment_id', 'user_id', 'action_id', 'backup_id', 'direction', 'status', 'stage',
        'disk', 'archives', 'scrubbed', 'error', 'expires_at', 'archives_deleted_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'archives' => 'array',
            'scrubbed' => 'boolean',
            'expires_at' => 'datetime',
            'archives_deleted_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    #[\Override]
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Environment, $this> */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Action, $this> */
    public function action(): BelongsTo
    {
        return $this->belongsTo(Action::class);
    }

    /** @return BelongsTo<Backup, $this> */
    public function backup(): BelongsTo
    {
        return $this->belongsTo(Backup::class);
    }
}
