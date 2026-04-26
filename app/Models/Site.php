<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

class Site extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id', 'agency_id', 'name', 'slug', 'type',
        'git_repo_path', 'git_remote_url', 'git_provider', 'git_token',
        'git_default_branch', 'git_develop_branch', 'status', 'custom_domain',
        'custom_domain_verified', 'billing_status', 'stripe_subscription_id',
        'billing_started_at', 'trial_ends_at', 'auto_security_updates',
        'auto_deploy_updates', 'php_version', 'drupal_version', 'drupal_package', 'preview_env_count',
        'last_deploy_at', 'last_backup_at', 'provision_log', 'agency_markup',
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
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function environments()
    {
        return $this->hasMany(Environment::class);
    }

    public function productionEnvironment()
    {
        return $this->hasOne(Environment::class)->where('type', 'production');
    }

    public function developEnvironment()
    {
        return $this->hasOne(Environment::class)->where('type', 'development');
    }

    public function previewEnvironments()
    {
        return $this->hasMany(Environment::class)->where('type', 'preview');
    }

    public function deployments()
    {
        return $this->hasMany(Deployment::class)->latest();
    }

    public function actions()
    {
        return $this->hasMany(Action::class)->latest();
    }

    public function backups()
    {
        return $this->hasMany(Backup::class)->latest();
    }

    public function buildCommands()
    {
        return $this->hasMany(BuildCommand::class)->orderBy('order');
    }

    public function securityUpdateRuns()
    {
        return $this->hasMany(SecurityUpdateRun::class)->latest();
    }

    public function usageRecords()
    {
        return $this->hasMany(UsageRecord::class);
    }

    public function currentUsage()
    {
        return $this->hasOne(UsageRecord::class)
            ->where('period', now()->format('Y-m'));
    }

    public function deletionRequests()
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
        if (! $this->attributes['git_token']) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['git_token']);
        } catch (\Exception) {
            return null;
        }
    }
}
