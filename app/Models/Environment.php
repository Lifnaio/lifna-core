<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class Environment extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'site_id', 'source_environment_id', 'name', 'slug', 'type', 'branch', 'url', 'status',
        'is_primary', 'php_version', 'server_path', 'database_name', 'port',
        'env_vars', 'auto_deploy', 'last_deploy_at', 'last_health_check_at',
        'health_ok', 'health_message',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'auto_deploy' => 'boolean',
            'health_ok' => 'boolean',
            'last_deploy_at' => 'datetime',
            'last_health_check_at' => 'datetime',
        ];
    }

    public function site()
    {
        return $this->belongsTo(Site::class);
    }

    public function source()
    {
        return $this->belongsTo(self::class, 'source_environment_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'source_environment_id');
    }

    public function deployments()
    {
        return $this->hasMany(Deployment::class)->latest();
    }

    public function actions()
    {
        return $this->hasMany(Action::class)->latest();
    }

    public function latestDeployment()
    {
        return $this->hasOne(Deployment::class)->latestOfMany();
    }

    public function backups()
    {
        return $this->hasMany(Backup::class)->latest();
    }

    public function usageRecords()
    {
        return $this->hasMany(UsageRecord::class);
    }

    public function isProduction(): bool
    {
        return $this->type === 'production';
    }

    public function isDevelopment(): bool
    {
        return $this->type === 'development';
    }

    public function isPreview(): bool
    {
        return $this->type === 'preview';
    }

    public function getEnvVarsDecrypted(): array
    {
        if (! isset($this->attributes['env_vars']) || ! $this->attributes['env_vars']) {
            return [];
        }
        try {
            $raw = $this->attributes['env_vars'];
            $decrypted = Crypt::decryptString($raw);

            return json_decode($decrypted, true) ?? [];
        } catch (\Exception) {
            return [];
        }
    }

    public function setEnvVarsAttribute(?array $value): void
    {
        if ($value === null) {
            $this->attributes['env_vars'] = null;

            return;
        }
        $this->attributes['env_vars'] = Crypt::encryptString(json_encode($value));
    }
}
