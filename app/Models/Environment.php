<?php

namespace App\Models;

use App\Jobs\ReportPreviewStatusJob;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/**
 * @property \Illuminate\Support\Carbon|null $uptime_status_changed_at
 * @property \Illuminate\Support\Carbon|null $uptime_checked_at
 * @property \Illuminate\Support\Carbon|null $uptime_monitored_since
 * @property \Illuminate\Support\Carbon|null $data_uploads_allowed_until
 */
class Environment extends Model
{
    use HasFactory, SoftDeletes;

    public const string DEFAULT_BUILD_COMMANDS = 'composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader';

    public const string DEFAULT_DEPLOY_COMMANDS = "drush updb -y\ndrush cim -y\ndrush cr";

    protected $fillable = [
        'site_id', 'server_id', 'source_environment_id', 'name', 'slug', 'type', 'branch', 'url', 'status', 'started_at',
        'is_primary', 'php_version', 'server_path', 'drupal_docroot', 'database_name', 'port', 'memory_cap_mb',
        'env_vars', 'pending_env_vars', 'env_vars_inheritable', 'auto_deploy', 'deploy_mode', 'deploy_strategy', 'current_release_id', 'build_commands', 'deploy_commands', 'inherit_build_commands', 'inherit_deploy_commands', 'share_env_vars_with_previews',
        'last_deploy_at', 'last_health_check_at', 'drupal_installed_at',
        'health_ok', 'health_message',
        'uptime_status', 'uptime_failures', 'uptime_status_changed_at', 'uptime_checked_at', 'uptime_monitored_since',
        'runner_update_outcome', 'runner_update_message', 'runner_update_at',
        'custom_domain', 'custom_domain_verified', 'domain_status', 'ssl_status',
        'domain_last_checked_at', 'domain_check_error',
        'db_name', 'db_user', 'db_password', 'meilisearch_master_key', 'rabbitmq_password',
        'runtime_versions', 'runtime_versions_checked_at', 'data_uploads_allowed_until',
    ];

    #[\Override]
    protected static function booted(): void
    {
        // The column defaults to manual for production's sake; test and preview environments should deploy on push.
        static::creating(function (Environment $env): void {
            if ($env->getAttribute('deploy_mode') === null) {
                $env->deploy_mode = $env->type === 'production' ? 'manual' : 'auto';
            }
        });
        static::created(fn (Environment $env) => ReportPreviewStatusJob::dispatchFor($env));
        static::updated(function (Environment $env): void {
            if ($env->wasChanged('status')) {
                ReportPreviewStatusJob::dispatchFor($env);
            }
        });
        static::deleted(fn (Environment $env) => ReportPreviewStatusJob::dispatchFor($env));
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'auto_deploy' => 'boolean',
            'env_vars_inheritable' => 'boolean',
            'health_ok' => 'boolean',
            'custom_domain_verified' => 'boolean',
            'started_at' => 'datetime',
            'last_deploy_at' => 'datetime',
            'runtime_versions' => 'array',
            'runtime_versions_checked_at' => 'datetime',
            'last_health_check_at' => 'datetime',
            'drupal_installed_at' => 'datetime',
            'inherit_build_commands' => 'boolean',
            'inherit_deploy_commands' => 'boolean',
            'share_env_vars_with_previews' => 'boolean',
            'domain_last_checked_at' => 'datetime',
            'runner_update_at' => 'datetime',
            'uptime_failures' => 'integer',
            'uptime_status_changed_at' => 'datetime',
            'uptime_checked_at' => 'datetime',
            'uptime_monitored_since' => 'datetime',
            'data_uploads_allowed_until' => 'datetime',
        ];
    }

    /** Whether this environment has ever served the site itself: a finished deployment, or a finished Drupal install. */
    public function hasGoneLive(): bool
    {
        return $this->last_deploy_at !== null || $this->drupal_installed_at !== null;
    }

    public const array COMMAND_KINDS = ['build', 'deploy'];

    /** @param  'build'|'deploy'  $kind */
    public function inheritsCommands(string $kind): bool
    {
        $flag = $kind === 'build' ? $this->inherit_build_commands : $this->inherit_deploy_commands;

        return $flag && $this->source instanceof self;
    }

    /**
     * The environment whose build or deploy commands this one runs: itself, or the nearest source it inherits them from.
     *
     * @param  'build'|'deploy'  $kind
     */
    public function commandSource(string $kind): self
    {
        $current = $this;
        $visited = [$this->id => true];
        while ($current->inheritsCommands($kind) && $current->source instanceof self && ! isset($visited[$current->source->id])) {
            $current = $current->source;
            $visited[$current->id] = true;
        }

        return $current;
    }

    public function resolvedBuildCommands(): ?string
    {
        return $this->commandSource('build')->build_commands;
    }

    public function resolvedDeployCommands(): ?string
    {
        return $this->commandSource('deploy')->deploy_commands;
    }

    public function hasCustomBuildCommands(): bool
    {
        return $this->resolvedBuildCommands() !== null;
    }

    public function hasCustomDeployCommands(): bool
    {
        return $this->resolvedDeployCommands() !== null;
    }

    public function effectiveBuildCommands(): string
    {
        return $this->resolvedBuildCommands() ?? self::DEFAULT_BUILD_COMMANDS;
    }

    public function effectiveDeployCommands(): string
    {
        return $this->resolvedDeployCommands() ?? self::DEFAULT_DEPLOY_COMMANDS;
    }

    public function isManualDeploy(): bool
    {
        return $this->deploy_mode === 'manual';
    }

    /** A push waits for someone to press Deploy: by choice, or because the workspace's plan is unpaid. */
    public function holdsAutomaticDeploys(): bool
    {
        if ($this->isManualDeploy()) {
            return true;
        }

        return $this->site instanceof Site && app(\App\Services\Billing\Workspaces\WorkspaceBilling::class)->pausesAutomaticDeploys($this->site);
    }

    public function usesArtifactDeploys(): bool
    {
        return $this->deploy_strategy === 'artifact';
    }

    /** @return BelongsTo<Release, $this> */
    public function currentRelease(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'current_release_id');
    }

    public function queuedDeployments()
    {
        return $this->hasMany(Deployment::class)->where('status', 'queued')->oldest();
    }

    /** @return HasMany<Deployment, $this> */
    public function pendingDeployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->awaitingRelease()->oldest();
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<self, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_environment_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'source_environment_id');
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class)->latest();
    }

    /** @return HasMany<EnvironmentWorker, $this> */
    public function workers(): HasMany
    {
        return $this->hasMany(EnvironmentWorker::class)->orderBy('id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(Action::class)->latest();
    }

    /** @return HasMany<ErrorIssue, $this> */
    public function errorIssues(): HasMany
    {
        return $this->hasMany(ErrorIssue::class);
    }

    /** @return HasMany<UptimeIncident, $this> */
    public function uptimeIncidents(): HasMany
    {
        return $this->hasMany(UptimeIncident::class);
    }

    public function errorTrackingKey(): string
    {
        $key = config('app.key');
        $key = is_string($key) ? $key : 'lifna';

        return hash_hmac('sha256', 'lifna-error-tracking:environment:' . $this->id, $key);
    }

    public function validErrorTrackingKey(?string $token): bool
    {
        return filled($token) && hash_equals($this->errorTrackingKey(), $token);
    }

    public function performanceKey(): string
    {
        $key = config('app.key');
        $key = is_string($key) ? $key : 'lifna';

        return hash_hmac('sha256', 'lifna-performance:environment:' . $this->id, $key);
    }

    public function validPerformanceKey(?string $token): bool
    {
        return filled($token) && hash_equals($this->performanceKey(), $token);
    }

    /** @return HasMany<PerformanceHour, $this> */
    public function performanceHours(): HasMany
    {
        return $this->hasMany(PerformanceHour::class);
    }

    /** @return HasMany<PerformanceRoute, $this> */
    public function performanceRoutes(): HasMany
    {
        return $this->hasMany(PerformanceRoute::class);
    }

    public function latestDeployment(): HasOne
    {
        return $this->hasOne(Deployment::class)->latestOfMany();
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class)->latest();
    }

    /** @return HasOne<ClientTask, $this> */
    public function clientTask(): HasOne
    {
        return $this->hasOne(ClientTask::class);
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    /** @param  array<mixed>  $health  a runHealthCheck() result */
    public function recordHealth(array $health): void
    {
        $this->update([
            'health_ok' => ($health['success'] ?? false) === true,
            'health_message' => is_string($health['message'] ?? null) ? $health['message'] : null,
            'last_health_check_at' => now(),
        ]);

        if (($health['drush_status'] ?? false) === true) {
            $this->markDrupalInstalled();
        }
    }

    // Sticky, so a later outage doesn't send the customer back to the installer.
    public function markDrupalInstalled(): void
    {
        if ($this->drupal_installed_at === null) {
            $this->update(['drupal_installed_at' => now()]);
        }
    }

    /** How people know the environment: Production is always "Production", whatever its branch is called. */
    public function label(): string
    {
        return $this->isProduction() ? 'Production' : $this->name;
    }

    public function isProduction(): bool
    {
        return $this->type === 'production';
    }

    /** Whether a developer may replace this environment's data. Production needs an owner to allow it for a while. */
    public function acceptsDataUploads(): bool
    {
        if (! $this->isProduction()) {
            return true;
        }

        return $this->data_uploads_allowed_until?->isFuture() === true;
    }

    public function isDevelopment(): bool
    {
        return $this->type === 'development';
    }

    public function isPreview(): bool
    {
        return $this->type === 'preview';
    }

    /** When a running preview will be stopped to free its resources, or null if it won't be. */
    public function autoStopsAt(): ?CarbonInterface
    {
        $site = $this->site;
        $minutes = $site instanceof Site ? $site->preview_auto_stop_minutes : 0;
        if (! $this->isPreview() || $this->status !== 'active' || $minutes <= 0) {
            return null;
        }

        $since = $this->started_at ?? $this->created_at;

        return $since instanceof CarbonInterface ? $since->copy()->addMinutes($minutes) : null;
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

    public function getPendingEnvVarsDecrypted(): ?array
    {
        if (! isset($this->attributes['pending_env_vars']) || ! $this->attributes['pending_env_vars']) {
            return null;
        }
        try {
            return json_decode(Crypt::decryptString($this->attributes['pending_env_vars']), true);
        } catch (\Exception) {
            return null;
        }
    }

    public function setPendingEnvVarsAttribute(?array $value): void
    {
        if ($value === null) {
            $this->attributes['pending_env_vars'] = null;

            return;
        }
        $this->attributes['pending_env_vars'] = Crypt::encryptString(json_encode($value));
    }

    /** True if a write should stage to pending_env_vars rather than applying immediately. */
    public function envVarsAreStaged(): bool
    {
        return $this->isManualDeploy();
    }

    /**
     * Diff between active and pending env vars, for the UI.
     * Returns ['added' => [...], 'changed' => [...], 'removed' => [...]] of key names.
     */
    public function envVarPendingDiff(): array
    {
        $pending = $this->getPendingEnvVarsDecrypted();
        if ($pending === null) {
            return ['added' => [], 'changed' => [], 'removed' => []];
        }
        $active = $this->getEnvVarsDecrypted();

        return [
            'added' => array_values(array_diff(array_keys($pending), array_keys($active))),
            'changed' => array_values(array_filter(
                array_intersect(array_keys($pending), array_keys($active)),
                fn (string $k): bool => $active[$k] !== $pending[$k],
            )),
            'removed' => array_values(array_diff(array_keys($active), array_keys($pending))),
        ];
    }

    /**
     * Resolved env vars for this environment, merged in inheritance order:
     * site (project) → source chain (root → leaf) → self.
     * Later layers override keys from earlier layers.
     */
    public function resolvedEnvVars(): array
    {
        $layers = [$this->site?->getEnvVarsDecrypted() ?? []];
        foreach ($this->inheritableAncestors() as $ancestor) {
            $layers[] = $ancestor->getEnvVarsDecrypted();
        }
        $layers[] = $this->getEnvVarsDecrypted();

        return array_merge(...$layers);
    }

    /**
     * Resolved env vars annotated with their source layer, for UI display.
     * Returns ['KEY' => ['value' => string, 'source' => 'site'|'parent:slug'|'self']].
     */
    public function resolvedEnvVarsWithSource(): array
    {
        $merged = [];
        foreach ($this->site?->getEnvVarsDecrypted() ?? [] as $k => $v) {
            $merged[$k] = ['value' => $v, 'source' => 'site'];
        }
        foreach ($this->inheritableAncestors() as $ancestor) {
            foreach ($ancestor->getEnvVarsDecrypted() as $k => $v) {
                $merged[$k] = ['value' => $v, 'source' => 'parent:' . $ancestor->slug];
            }
        }
        foreach ($this->getEnvVarsDecrypted() as $k => $v) {
            $merged[$k] = ['value' => $v, 'source' => 'self'];
        }

        return $merged;
    }

    public function setDbPasswordAttribute(?string $value): void
    {
        $this->attributes['db_password'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getDbPasswordDecrypted(): ?string
    {
        if (! ($this->attributes['db_password'] ?? null)) {
            return null;
        }
        try {
            return Crypt::decryptString($this->attributes['db_password']);
        } catch (\Exception) {
            return null;
        }
    }

    public function setMeilisearchMasterKeyAttribute(?string $value): void
    {
        $this->attributes['meilisearch_master_key'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getMeilisearchMasterKeyDecrypted(): ?string
    {
        $encrypted = $this->attributes['meilisearch_master_key'] ?? null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Exception) {
            return null;
        }
    }

    /** Meilisearch refuses to start in production mode with a master key under 16 bytes. */
    public function ensureMeilisearchMasterKey(): string
    {
        $key = $this->getMeilisearchMasterKeyDecrypted();
        if ($key === null) {
            $key = bin2hex(random_bytes(24));
            $this->meilisearch_master_key = $key;
            $this->save();
        }

        return $key;
    }

    public function setRabbitmqPasswordAttribute(?string $value): void
    {
        $this->attributes['rabbitmq_password'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getRabbitmqPasswordDecrypted(): ?string
    {
        $encrypted = $this->attributes['rabbitmq_password'] ?? null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Exception) {
            return null;
        }
    }

    /** Hex only, so it is safe unescaped in an amqp:// URL. */
    public function ensureRabbitmqPassword(): string
    {
        $password = $this->getRabbitmqPasswordDecrypted();
        if ($password === null) {
            $password = bin2hex(random_bytes(24));
            $this->rabbitmq_password = $password;
            $this->save();
        }

        return $password;
    }

    /**
     * Source environments from root to immediate parent (excluding self).
     * Cycle-safe via visited-id guard.
     */
    /**
     * Ancestors whose variables flow down; an environment can keep its own to itself.
     *
     * @return list<Environment>
     */
    public function inheritableAncestors(): array
    {
        return array_values(array_filter(
            $this->ancestorChain(),
            fn (Environment $ancestor): bool => $ancestor->env_vars_inheritable !== false
                && ($this->type !== 'preview' || $ancestor->share_env_vars_with_previews),
        ));
    }

    public function ancestorChain(): array
    {
        $chain = [];
        $visited = [$this->id => true];
        $current = $this->source;

        while ($current && ! isset($visited[$current->id])) {
            array_unshift($chain, $current);
            $visited[$current->id] = true;
            $current = $current->source;
        }

        return $chain;
    }

    /**
     * An environment on a legacy version keeps it as a choice, so it can stay put while another environment tries a newer one.
     *
     * @return list<string>
     */
    public function phpVersionChoices(): array
    {
        return Site::phpVersionChoicesFor($this->phpVersion());
    }

    public function phpVersion(): string
    {
        $site = $this->site;

        $version = $this->php_version ?: ($site instanceof Site ? $site->php_version : null);

        return is_string($version) && $version !== '' ? $version : config()->string('lifna.default_php_version', '8.4');
    }
}
