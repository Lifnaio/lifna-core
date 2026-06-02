<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class Site extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id', 'agency_id', 'name', 'slug', 'type',
        'git_repo_path', 'git_remote_url', 'git_provider', 'git_token',
        'git_default_branch', 'git_develop_branch', 'status', 'custom_domain',
        'custom_domain_verified', 'domain_status', 'ssl_status', 'domain_last_checked_at', 'domain_check_error',
        'billing_status', 'stripe_subscription_id', 'payment_failed_at',
        'billing_started_at', 'trial_ends_at', 'auto_security_updates', 'update_policy',
        'auto_deploy_updates', 'php_version', 'drupal_version', 'drupal_package', 'preview_env_count',
        'last_deploy_at', 'last_backup_at', 'provision_log', 'agency_markup',
        'env_vars', 'sanitize_overrides', 'storage_addon_blocks',
        'redis_enabled', 'solr_enabled', 'solr_addon_active',
        'email_use_platform_relay', 'smtp_host', 'smtp_port', 'smtp_username',
        'smtp_password', 'smtp_encryption', 'smtp_from_address', 'smtp_from_name',
        'db_driver', 'db_root_password',
    ];

    protected function casts(): array
    {
        return [
            'billing_started_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'last_deploy_at' => 'datetime',
            'last_backup_at' => 'datetime',
            'custom_domain_verified' => 'boolean',
            'auto_security_updates' => 'boolean',
            'auto_deploy_updates' => 'boolean',
            'agency_markup' => 'array',
            'sanitize_overrides' => 'array',
            'redis_enabled' => 'boolean',
            'solr_enabled' => 'boolean',
            'solr_addon_active' => 'boolean',
            'email_use_platform_relay' => 'boolean',
            'domain_last_checked_at' => 'datetime',
            'payment_failed_at' => 'datetime',
        ];
    }

    public function deploysBlocked(): bool
    {
        if (in_array($this->billing_status, ['restricted', 'suspended', 'cancelled'], true)) {
            return true;
        }

        return $this->storageHardBlocked();
    }

    /**
     * Memoized storage hard-block check. UsageService::storageStatus hits the DB
     * (currentUsage relation), and deploysBlocked is called from views + auth
     * checks repeatedly per request — without this we'd issue N queries per render.
     */
    public function storageHardBlocked(): bool
    {
        if (! property_exists($this, 'cachedStorageHardBlocked') || $this->cachedStorageHardBlocked === null) {
            $this->cachedStorageHardBlocked = app(\App\Services\UsageService::class)
                ->storageStatus($this)['hard_block'];
        }

        return $this->cachedStorageHardBlocked;
    }

    private ?bool $cachedStorageHardBlocked = null;

    public function suspended(): bool
    {
        return $this->billing_status === 'suspended';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    public function productionEnvironment(): HasOne
    {
        return $this->hasOne(Environment::class)->where('type', 'production');
    }

    public function developEnvironment(): HasOne
    {
        return $this->hasOne(Environment::class)->where('type', 'development');
    }

    public function previewEnvironments(): HasMany
    {
        return $this->hasMany(Environment::class)->where('type', 'preview');
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->latest();
    }

    public function actions(): HasMany
    {
        return $this->hasMany(Action::class)->latest();
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class)->latest();
    }

    public function buildCommands(): HasMany
    {
        return $this->hasMany(BuildCommand::class)->orderBy('order');
    }

    public function securityUpdateRuns(): HasMany
    {
        return $this->hasMany(SecurityUpdateRun::class)->latest();
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    public function currentUsage(): HasOne
    {
        return $this->hasOne(UsageRecord::class)
            ->where('period', now()->format('Y-m'));
    }

    public function deletionRequests(): MorphMany
    {
        return $this->morphMany(DeletionRequest::class, 'deletable');
    }

    public function getMainUrlAttribute(): string
    {
        if ($this->custom_domain && $this->custom_domain_verified) {
            return 'https://' . $this->custom_domain;
        }

        return $this->buildSiteUrl($this->slug);
    }

    public function getDevelopUrlAttribute(): string
    {
        return $this->buildSiteUrl('develop.' . $this->slug);
    }

    public function getPreviewUrl(string $branch): string
    {
        $safe = preg_replace('/[^a-z0-9\-]/', '-', strtolower($branch));
        $safe = trim($safe, '-');

        return $this->buildSiteUrl($safe . '.' . $this->slug);
    }

    private function buildSiteUrl(string $hostPrefix): string
    {
        $domain = config('lifna.domain');
        $isLocal = str_ends_with($domain, '.test');
        $scheme = $isLocal ? 'http' : 'https';
        $port = $isLocal ? ':' . config('lifna.local_port') : '';

        return $scheme . '://' . $hostPrefix . '.' . $domain . $port;
    }

    public function isFree(): bool
    {
        return $this->billing_status === 'free';
    }

    public function isInTrialPeriod(): bool
    {
        if ($this->trial_ends_at === null) {
            return now()->diffInDays($this->created_at, false) < config('lifna.free_trial_days');
        }

        return now()->isBefore($this->trial_ends_at);
    }

    public function isBillingRequired(): bool
    {
        return $this->custom_domain !== null && $this->billing_status === 'free';
    }

    public function canAddPreviewEnvironment(): bool
    {
        return $this->preview_env_count < config('lifna.max_preview_environments');
    }

    // Store encrypted git token
    public function setGitTokenAttribute(?string $value): void
    {
        $this->attributes['git_token'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getGitTokenDecrypted(): ?string
    {
        if (! ($this->attributes['git_token'] ?? null)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['git_token']);
        } catch (\Exception) {
            return null;
        }
    }

    public function getEnvVarsDecrypted(): array
    {
        if (! isset($this->attributes['env_vars']) || ! $this->attributes['env_vars']) {
            return [];
        }
        try {
            return json_decode(Crypt::decryptString($this->attributes['env_vars']), true) ?? [];
        } catch (\Exception) {
            return [];
        }
    }

    public function setEnvVarsAttribute(?array $value): void
    {
        if ($value === null || $value === []) {
            $this->attributes['env_vars'] = null;

            return;
        }
        $this->attributes['env_vars'] = Crypt::encryptString(json_encode($value));
    }

    public function setSmtpPasswordAttribute(?string $value): void
    {
        $this->attributes['smtp_password'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getSmtpPasswordDecrypted(): ?string
    {
        if (! ($this->attributes['smtp_password'] ?? null)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['smtp_password']);
        } catch (\Exception) {
            return null;
        }
    }

    public function setDbRootPasswordAttribute(?string $value): void
    {
        $this->attributes['db_root_password'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getDbRootPasswordDecrypted(): ?string
    {
        if (! ($this->attributes['db_root_password'] ?? null)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['db_root_password']);
        } catch (\Exception) {
            return null;
        }
    }

    public function usesMariadb(): bool
    {
        return $this->db_driver === 'mariadb';
    }
}
