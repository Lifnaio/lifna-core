<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DataExportRequest extends Model
{
    protected $fillable = [
        'user_id', 'site_id', 'environment_id', 'type', 'status',
        'download_token', 'file_path', 'file_size', 'expires_at',
        'downloaded_at', 'gdpr_warning_shown',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'downloaded_at' => 'datetime',
        ];
    }

    #[\Override]
    protected static function boot(): void
    {
        parent::boot();
        static::creating(function ($model): void {
            $model->download_token ??= Str::random(64);
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function environment()
    {
        return $this->belongsTo(Environment::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    public function isReady(): bool
    {
        return $this->status === 'ready' && ! $this->isExpired();
    }
}
