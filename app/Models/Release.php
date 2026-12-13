<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An immutable, signed build of one site's code at one commit.
 *
 * @property int $id
 * @property string $uid
 * @property int $site_id
 * @property string|null $source_repository
 * @property string $source_commit
 * @property string|null $source_ref
 * @property string $status
 * @property string|null $storage_disk
 * @property string|null $artifact_path
 * @property int|null $artifact_size
 * @property string|null $artifact_digest
 * @property string|null $signing_key_id
 * @property array<string, mixed>|null $runtime
 * @property array<string, mixed>|null $validation
 * @property array<string, mixed>|null $dependencies
 * @property array<string, mixed>|null $provenance
 * @property string|null $failure_reason
 * @property string|null $build_log
 * @property \Illuminate\Support\Carbon|null $build_started_at
 * @property \Illuminate\Support\Carbon|null $build_finished_at
 * @property \Illuminate\Support\Carbon|null $heartbeat_at
 * @property \Illuminate\Support\Carbon|null $cancel_requested_at
 * @property \Illuminate\Support\Carbon|null $built_at
 * @property \Illuminate\Support\Carbon|null $published_at
 * @property \Illuminate\Support\Carbon|null $expired_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Site|null $site
 */
class Release extends Model
{
    /** @use HasFactory<\Database\Factories\ReleaseFactory> */
    use HasFactory;
    use HasUlids;

    public const array STATUSES = ['building', 'published', 'failed', 'cancelled', 'expired'];

    protected $fillable = [
        'site_id',
        'source_repository',
        'source_commit',
        'source_ref',
        'status',
        'storage_disk',
        'artifact_path',
        'artifact_size',
        'artifact_digest',
        'signing_key_id',
        'runtime',
        'validation',
        'dependencies',
        'provenance',
        'failure_reason',
        'build_log',
        'build_started_at',
        'build_finished_at',
        'heartbeat_at',
        'cancel_requested_at',
        'built_at',
        'published_at',
        'expired_at',
    ];

    /** @return list<string> */
    #[\Override]
    public function uniqueIds(): array
    {
        return ['uid'];
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'artifact_size' => 'integer',
            'runtime' => 'array',
            'validation' => 'array',
            'dependencies' => 'array',
            'provenance' => 'array',
            'built_at' => 'datetime',
            'published_at' => 'datetime',
            'expired_at' => 'datetime',
            'build_started_at' => 'datetime',
            'build_finished_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return HasMany<Deployment, $this> */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function appendBuildLog(string $line): void
    {
        $this->update([
            'build_log' => ltrim(($this->build_log ?? '') . "\n" . rtrim($line)),
            'heartbeat_at' => now(),
        ]);
    }

    public function manifestPath(): ?string
    {
        return $this->artifact_path ? preg_replace('/\.tar\.gz$/', '.json', $this->artifact_path) : null;
    }

    public function signaturePath(): ?string
    {
        return $this->artifact_path ? preg_replace('/\.tar\.gz$/', '.sig', $this->artifact_path) : null;
    }
}
