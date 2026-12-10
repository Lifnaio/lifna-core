<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class DataExportRequest extends Model
{
    protected $hidden = ['encrypted_key', 'download_token', 'file_path'];

    protected $fillable = [
        'user_id', 'site_id', 'environment_id', 'type', 'status',
        'download_token', 'file_path', 'file_size', 'expires_at',
        'downloaded_at', 'gdpr_warning_shown', 'encrypted_key', 'stage',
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

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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

    public function isExpired(): bool
    {
        return $this->expires_at && $this->expires_at->isPast();
    }

    public function isReady(): bool
    {
        return $this->status === 'ready' && ! $this->isExpired();
    }

    public function downloadUrl(): string
    {
        return URL::temporarySignedRoute('exports.download', now()->addMinutes(10), ['token' => $this->download_token]);
    }

    public function setExportKey(string $key): void
    {
        $this->encrypted_key = Crypt::encryptString(base64_encode($key));
    }

    public function getExportKeyDecrypted(): ?string
    {
        if (! $this->encrypted_key) {
            return null;
        }

        $key = base64_decode(Crypt::decryptString($this->encrypted_key), true);

        return $key === false ? null : $key;
    }
}
