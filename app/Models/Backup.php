<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property array<string, string>|null $offsite_paths
 */
class Backup extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'site_id', 'environment_id', 'created_by', 'type', 'status',
        'retention_tier', 'storage_disk', 'offsite_status', 'offsite_paths', 'db_path', 'files_path', 'private_files_path',
        'size_bytes', 'checksum', 'integrity_checksum', 'notes', 'expires_at', 'deleted_at_storage', 'verified_at', 'restore_tested_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'deleted_at_storage' => 'datetime',
            'verified_at' => 'datetime',
            'restore_tested_at' => 'datetime',
            'offsite_paths' => 'array',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getSizeFormattedAttribute(): string
    {
        if (! $this->size_bytes) {
            return 'Unknown';
        }
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = $this->size_bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < 3) {
            $size /= 1024;
            $unit++;
        }

        return round($size, 2) . ' ' . $units[$unit];
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }
}
