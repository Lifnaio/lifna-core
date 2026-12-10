<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PlatformBackup extends Model
{
    use HasFactory;

    protected $fillable = [
        'type', 'status', 'retention_tier', 'storage_disk', 'local_path', 'offsite_path',
        'encryption_algorithm', 'size_bytes', 'checksum', 'integrity_checksum', 'notes',
        'verified_at', 'restore_tested_at', 'expires_at',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'restore_tested_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }
}
