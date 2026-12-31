<?php

namespace App\Models;

use App\Enums\IntegrationProvider;
use App\Enums\ResourcePreset;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/**
 * @property ResourcePreset $resource_preset
 */
class Site extends Model
{
    use HasFactory, SoftDeletes;

    /** Names that would make a customer's address look like part of Lifna. */
    public const array RESERVED_SLUGS = [
        'www', 'cloud', 'app', 'api', 'admin', 'account', 'login', 'auth', 'sso', 'secure', 'billing', 'pay', 'support', 'help',
        'status', 'docs', 'mail', 'smtp', 'webmail', 'ns1', 'ns2', 'mcp', 'pilot', 'pod', 'shell', 'lifna', 'staging', 'demo',
    ];

    private ?bool $runsOnPods = null;

    /** @var array<string, string> Environment types that can have their own site-wide build steps. */
    public const array BUILD_STEP_TYPES = ['production' => 'Production', 'development' => 'Development', 'preview' => 'Preview'];

    protected $fillable = [
        'user_id', 'agency_id', 'team_id', 'name', 'slug', 'type', 'hosting', 'server_id', 'staging_server_id', 'resource_preset',
        'git_repo_path', 'git_remote_url', 'git_provider', 'git_token', 'github_installation_id',
        'git_default_branch', 'git_develop_branch', 'github_webhook_checked_at', 'status', 'custom_domain',
        'custom_domain_verified', 'domain_status', 'ssl_status', 'domain_last_checked_at', 'domain_check_error',
        'billing_status', 'stripe_subscription_id', 'payment_failed_at',
        'billing_started_at', 'trial_ends_at', 'auto_security_updates', 'pilot_security_updates_enabled', 'update_policy',
        'auto_deploy_updates', 'php_version', 'drupal_version', 'drupal_package', 'preview_env_count', 'preview_auto_stop_minutes', 'preview_auto_start', 'preview_auto_deploy', 'preview_cleanup_on_close',
        'last_deploy_at', 'last_backup_at', 'provision_log', 'agency_markup',
        'env_vars', 'sanitize_overrides', 'storage_addon_blocks', 'visitor_addon_blocks', 'storage_alert_level',
        'redis_enabled', 'meilisearch_enabled', 'rabbitmq_enabled', 'build_steps',
        'email_use_platform_relay', 'email_sending_enabled', 'relay_from_address', 'relay_from_name',
        'sending_domain_id', 'resend_api_key_id', 'resend_api_key', 'resend_api_key_domain_id',
        'smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_encryption', 'smtp_from_address', 'smtp_from_name',
        'hide_from_search_engines', 'access_allowed_ips',
        'bunny_cdn_enabled', 'bunny_pull_zone_id', 'bunny_pull_zone_name', 'bunny_cdn_hostname',
        'bunny_last_synced_at', 'bunny_last_error', 'bunny_cache_defaults_at',
        'db_driver', 'db_root_password', 'redis_password',
    ];

    protected $hidden = ['resend_api_key'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'preview_auto_stop_minutes' => 'integer',
            'preview_auto_start' => 'boolean',
            'preview_auto_deploy' => 'boolean',
            'preview_cleanup_on_close' => 'boolean',
            'billing_started_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'last_deploy_at' => 'datetime',
            'last_backup_at' => 'datetime',
            'github_webhook_checked_at' => 'datetime',
            'custom_domain_verified' => 'boolean',
            'auto_security_updates' => 'boolean',
            'pilot_security_updates_enabled' => 'boolean',
            'auto_deploy_updates' => 'boolean',
            'agency_markup' => 'array',
            'sanitize_overrides' => 'array',
            'resource_preset' => ResourcePreset::class,
            'redis_enabled' => 'boolean',
            'meilisearch_enabled' => 'boolean',
            'rabbitmq_enabled' => 'boolean',
            'email_use_platform_relay' => 'boolean',
            'email_sending_enabled' => 'boolean',
            'hide_from_search_engines' => 'boolean',
            'access_allowed_ips' => 'array',
            'build_steps' => 'array',
            'bunny_cdn_enabled' => 'boolean',
            'bunny_last_synced_at' => 'datetime',
            'bunny_cache_defaults_at' => 'datetime',
            'domain_last_checked_at' => 'datetime',
            'payment_failed_at' => 'datetime',
            'storage_alert_level' => 'integer',
            'visitor_addon_blocks' => 'integer',
        ];
    }

    public function starterPackage(): string
    {
        return $this->drupal_package ?: 'drupal/cms';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function starters(): array
    {
        $starters = config('lifna.site_starters');
        if (! is_array($starters)) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $starters */
        return $starters;
    }

    /**
     * @return list<string>
     */
    public static function phpVersionsForNewSites(): array
    {
        $legacy = array_filter(config()->array('lifna.legacy_php_versions', []), is_string(...));
        $supported = array_filter(config()->array('lifna.supported_php_versions', []), is_string(...));

        return array_values(array_diff($supported, $legacy));
    }

    /**
     * A site already on a legacy version keeps it as a choice so saving the
     * runtime form without changing PHP does not force an upgrade.
     *
     * @return list<string>
     */
    public function phpVersionChoices(): array
    {
        return self::phpVersionChoicesFor($this->php_version);
    }

    /**
     * @return list<string>
     */
    public static function phpVersionChoicesFor(?string $current): array
    {
        $choices = self::phpVersionsForNewSites();
        $current = (string) $current;

        if (! in_array($current, $choices, true) && in_array($current, config()->array('lifna.supported_php_versions', []), true)) {
            array_unshift($choices, $current);
        }

        return $choices;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function starter(): ?array
    {
        return self::starters()[$this->starterPackage()] ?? null;
    }

    public function starterInstallProfile(): string
    {
        $profile = $this->starter()['install_profile'] ?? null;

        return is_string($profile) && $profile !== '' ? $profile : 'standard';
    }

    public function starterVersion(): string
    {
        $version = $this->starter()['version'] ?? null;

        return is_string($version) ? $version : '';
    }

    public function accessAllowedIps(): array
    {
        return array_values(array_filter($this->access_allowed_ips ?? []));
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
        // A site on its owner's own server is limited by that server's disk, which its capacity checks watch,
        // not by a per-site allowance.
        if ($this->isDedicated() || $this->runsOnOwnServer()) {
            return false;
        }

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

    /**
     * The customer's own server a dedicated site runs on; null for sites on Lifna's shared Pods.
     *
     * @return BelongsTo<Server, $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * Where a dedicated site's staging, previews and updates go instead of its live server; null keeps them together.
     *
     * @return BelongsTo<Server, $this>
     */
    public function stagingServer(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'staging_server_id');
    }

    public function isDedicated(): bool
    {
        return $this->hosting === 'dedicated';
    }

    /**
     * The server the site's owner can call theirs: the one picked for a dedicated site, or a pooled server
     * that was handed to the owner with the site's Production on it. Null for a site on Lifna's own servers.
     */
    public function ownServer(): ?Server
    {
        $production = $this->productionEnvironment;
        $server = $this->isDedicated() ? $this->server : ($production instanceof Environment ? $production->server : null);

        return $server instanceof Server && $server->user_id === $this->user_id ? $server : null;
    }

    public function runsOnOwnServer(): bool
    {
        return $this->ownServer() instanceof Server;
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The environments a person can choose between on a site page, live site first. Pilot's update copies are left out.
     *
     * @return Collection<int, Environment>
     */
    public function selectableEnvironments(): Collection
    {
        return Environment::query()
            ->where('site_id', $this->id)
            ->where('type', '!=', 'update')
            ->get()
            ->sortBy(fn (Environment $environment): int => ['production' => 0, 'development' => 1, 'preview' => 2][$environment->type] ?? 3)
            ->values();
    }

    public function environments(): HasMany
    {
        return $this->hasMany(Environment::class);
    }

    /** @return HasMany<SiteIntegration, $this> */
    public function integrations(): HasMany
    {
        return $this->hasMany(SiteIntegration::class);
    }

    public function activeIntegration(IntegrationProvider $provider): ?SiteIntegration
    {
        $integration = $this->relationLoaded('integrations')
            ? $this->integrations->first(fn (SiteIntegration $integration): bool => $integration->provider === $provider)
            : $this->integrations()->where('provider', $provider->value)->first();

        return $integration instanceof SiteIntegration && $integration->enabled && $integration->getSecretDecrypted() ? $integration : null;
    }

    /** @return HasMany<SiteDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(SiteDomain::class)->orderByDesc('is_primary')->orderBy('domain');
    }

    /** @return HasOne<SiteFavicon, $this> */
    public function favicon(): HasOne
    {
        return $this->hasOne(SiteFavicon::class);
    }

    /** @return HasOne<SiteDomain, $this> */
    public function primaryDomain(): HasOne
    {
        return $this->hasOne(SiteDomain::class)->where('is_primary', true);
    }

    /**
     * The servers this site's environments run on, the one with Production first. A site on a formerly pooled server
     * names it only on its environments, and a new site only on itself until it has some.
     *
     * @return \Illuminate\Support\Collection<int, Server>
     */
    public function hostingServers(): \Illuminate\Support\Collection
    {
        $production = $others = [];
        foreach ($this->environments as $env) {
            if (! $env instanceof Environment) {
                continue;
            }
            if (! $env->server instanceof Server) {
                continue;
            }
            if ($env->type === 'production') {
                $production[] = $env->server;
            } else {
                $others[] = $env->server;
            }
        }

        return collect([...$production, ...$others, $this->server])->filter()->unique('id')->values();
    }

    /**
     * Live environments a security audit inspects; Pilot's temporary copies are left out.
     *
     * @return HasMany<Environment, $this>
     */
    public function auditableEnvironments(): HasMany
    {
        return $this->environments()
            ->where('status', 'active')
            ->whereNotIn('id', PilotTask::query()->where('site_id', $this->id)->whereNotNull('environment_id')->select('environment_id'));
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

    /** @return HasMany<Release, $this> */
    public function releases(): HasMany
    {
        return $this->hasMany(Release::class);
    }

    /** @return HasMany<Deployment, $this> */
    public function queuedDeployments(): HasMany
    {
        // Pilot manages deploys to its own update environments, so they never need a person.
        // whereHas also drops rows left behind by soft-deleted environments.
        return $this->hasMany(Deployment::class)
            ->awaitingRelease()
            ->whereHas('environment', fn ($query) => $query->where('type', '!=', 'update'));
    }

    public function actions(): HasMany
    {
        return $this->hasMany(Action::class)->latest();
    }

    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class)->latest();
    }

    /** The site-wide build script that runs for one environment type, after the environment's own build commands. */
    public function buildStepsFor(string $environmentType): string
    {
        return $this->inheritsProductionBuildSteps($environmentType)
            ? $this->ownBuildStepsFor('production')
            : $this->ownBuildStepsFor($environmentType);
    }

    /** The script saved for this type, even while it is set to use Production's instead. */
    public function ownBuildStepsFor(string $environmentType): string
    {
        $script = $this->build_steps[$environmentType] ?? null;

        return is_string($script) ? $script : '';
    }

    public function inheritsProductionBuildSteps(string $environmentType): bool
    {
        if ($environmentType === 'production') {
            return false;
        }
        // Sites that never saved build steps start with every type following Production.
        if ($this->build_steps === null) {
            return true;
        }
        $inherit = $this->build_steps['inherit'] ?? [];

        return is_array($inherit) && in_array($environmentType, $inherit, true);
    }

    /** @return HasMany<SecurityAudit, $this> */
    public function securityAudits(): HasMany
    {
        return $this->hasMany(SecurityAudit::class)->latest();
    }

    /** @return HasMany<SecurityFinding, $this> */
    public function securityFindings(): HasMany
    {
        return $this->hasMany(SecurityFinding::class)->latest('detected_at');
    }

    /** @return HasMany<PilotTask, $this> */
    public function pilotTasks(): HasMany
    {
        return $this->hasMany(PilotTask::class)->latest();
    }

    /**
     * Security updates still in flight or waiting on a person; failed, cancelled and
     * resolved tasks drop out of the sidebar and Sites list markers.
     *
     * @return HasMany<PilotTask, $this>
     */
    public function openPilotTasks(): HasMany
    {
        return $this->hasMany(PilotTask::class)->whereIn('state', [
            'detected',
            'planning',
            'branch_created',
            'update_applied',
            'environment_building',
            'testing',
            'ci_pending',
            'ready_for_review',
            'needs_review',
        ]);
    }

    /** @return HasMany<PilotEvent, $this> */
    public function pilotEvents(): HasMany
    {
        return $this->hasMany(PilotEvent::class)->latest();
    }

    /** @return HasMany<ClientTask, $this> */
    public function clientTasks(): HasMany
    {
        return $this->hasMany(ClientTask::class)->latest();
    }

    public function usageRecords(): HasMany
    {
        return $this->hasMany(UsageRecord::class);
    }

    /** @return HasMany<SiteVisitorDay, $this> */
    public function visitorDays(): HasMany
    {
        return $this->hasMany(SiteVisitorDay::class);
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

    /** What is holding up this site's deletion, or null when nothing is. */
    public function deletionWaitingReason(): ?string
    {
        if ($this->status !== 'deleting') {
            return null;
        }
        $reason = $this->deletionRequests()->where('status', 'pending')->whereNotNull('waiting_reason')->latest('id')->value('waiting_reason');

        return is_string($reason) ? $reason : null;
    }

    public function getMainUrlAttribute(): string
    {
        $host = $this->verifiedLiveDomainHost();
        if ($host !== null) {
            return 'https://' . $host;
        }

        if ($this->custom_domain && $this->custom_domain_verified) {
            return 'https://' . $this->custom_domain;
        }

        return $this->buildSiteUrl($this->slug);
    }

    private function verifiedLiveDomainHost(): ?string
    {
        /** @var SiteDomain|null $primaryDomain */
        $primaryDomain = $this->relationLoaded('primaryDomain') ? $this->primaryDomain : null;
        if ($primaryDomain?->verified && filled($primaryDomain->domain)) {
            return $primaryDomain->domain;
        }

        /** @var SiteDomain|null $domain */
        $domain = null;
        if ($this->relationLoaded('domains')) {
            $domain = $this->domains->first(fn (SiteDomain $domain): bool => $domain->is_primary && $domain->verified)
                ?: $this->domains->firstWhere('verified', true);
        } else {
            $domain = $this->domains()->where('is_primary', true)->where('verified', true)->first()
                ?? $this->domains()->where('verified', true)->first();
        }

        return $domain instanceof SiteDomain && filled($domain->domain) ? $domain->domain : null;
    }

    public function getDefaultDomainUrlAttribute(): string
    {
        $host = $this->defaultDomainHost();

        return $host ? 'https://' . $host : $this->buildSiteUrl($this->slug);
    }

    private function defaultDomainHost(): ?string
    {
        /** @var SiteDomain|null $primaryDomain */
        $primaryDomain = $this->relationLoaded('primaryDomain') ? $this->primaryDomain : null;
        if ($primaryDomain instanceof SiteDomain && filled($primaryDomain->domain)) {
            return $primaryDomain->domain;
        }

        /** @var SiteDomain|null $domain */
        $domain = null;
        if ($this->relationLoaded('domains')) {
            $domain = $this->domains->firstWhere('is_primary', true) ?? $this->domains->first();
        } else {
            $domain = $this->domains()->where('is_primary', true)->first() ?? $this->domains()->first();
        }

        if ($domain instanceof SiteDomain && filled($domain->domain)) {
            return $domain->domain;
        }

        return $this->custom_domain ?: null;
    }

    /** @return array<int, string> */
    public function verifiedCustomDomains(): array
    {
        if ($this->relationLoaded('domains')) {
            return $this->domains
                ->where('verified', true)
                ->pluck('domain')
                ->filter(fn (mixed $domain): bool => is_string($domain))
                ->values()
                ->all();
        }

        return $this->domains()
            ->where('verified', true)
            ->pluck('domain')
            ->filter(fn (mixed $domain): bool => is_string($domain))
            ->values()
            ->all();
    }

    /** @return HasMany<SiteSendingDomain, $this> */
    public function sendingDomains(): HasMany
    {
        return $this->hasMany(SiteSendingDomain::class)->orderBy('domain');
    }

    /** @return BelongsTo<SiteSendingDomain, $this> */
    public function sendingDomain(): BelongsTo
    {
        return $this->belongsTo(SiteSendingDomain::class, 'sending_domain_id');
    }

    public function sendsThroughRelay(): bool
    {
        return $this->email_sending_enabled && $this->email_use_platform_relay;
    }

    public function relaySenderReady(): bool
    {
        $domain = $this->sendingDomain;

        return $domain instanceof SiteSendingDomain
            && $domain->isVerified()
            && filled($this->relay_from_address)
            && str_ends_with(strtolower((string) $this->relay_from_address), '@' . strtolower($domain->domain));
    }

    public function relayFromAddress(): string
    {
        if ($this->relaySenderReady()) {
            return (string) $this->relay_from_address;
        }

        // A live site always uses Lifna's production sender, even from a staging install
        // whose own default sender Resend would refuse.
        if ($this->verifiedCustomDomains() !== [] || filled($this->custom_domain)) {
            return 'noreply@lifna.io';
        }

        $fallback = config('lifna.platform_smtp.from_address');

        return is_scalar($fallback) ? (string) $fallback : 'noreply@lifna.io';
    }

    public function relayFromName(): string
    {
        return filled($this->relay_from_name) ? (string) $this->relay_from_name : (string) $this->name;
    }

    public function setResendApiKeyAttribute(?string $value): void
    {
        $this->attributes['resend_api_key'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getResendApiKeyDecrypted(): ?string
    {
        $encrypted = $this->attributes['resend_api_key'] ?? null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Exception) {
            return null;
        }
    }

    public function getDevelopUrlAttribute(): string
    {
        return $this->buildSiteUrl('develop.' . $this->slug);
    }

    public function getGitRepositoryUrlAttribute(): ?string
    {
        if ($this->git_provider !== 'github' || blank($this->git_remote_url)) {
            return null;
        }

        $remote = trim((string) $this->git_remote_url);

        if (preg_match('/^git@github\.com:([^\/:]+\/[^\/:]+?)(?:\.git)?$/', $remote, $matches)) {
            return 'https://github.com/' . preg_replace('/\.git$/', '', $matches[1]);
        }

        if (preg_match('/^ssh:\/\/git@github\.com\/([^\/:]+\/[^\/:]+?)(?:\.git)?$/', $remote, $matches)) {
            return 'https://github.com/' . preg_replace('/\.git$/', '', $matches[1]);
        }

        $parts = parse_url($remote);
        if (($parts['host'] ?? null) !== 'github.com') {
            return null;
        }

        $path = trim($parts['path'] ?? '', '/');
        if (! preg_match('/^[^\/:]+\/[^\/:]+(?:\.git)?$/', $path)) {
            return null;
        }

        return 'https://github.com/' . preg_replace('/\.git$/', '', $path);
    }

    /** "owner/repo" for a GitHub site, or null. */
    public function githubRepositoryFullName(): ?string
    {
        $url = $this->git_repository_url;

        return $url === null ? null : substr($url, strlen('https://github.com/'));
    }

    public function gitCommitUrl(?string $commitHash): ?string
    {
        if (blank($commitHash) || ! $this->git_repository_url) {
            return null;
        }

        return $this->git_repository_url . '/commit/' . $commitHash;
    }

    public function getPreviewUrl(string $branch): string
    {
        $safe = preg_replace('/[^a-z0-9\-]/', '-', strtolower($branch));
        $safe = trim((string) $safe, '-');

        return $this->buildSiteUrl($safe . '.' . $this->slug);
    }

    /** The domain the site's Lifna hostnames live under: the Pod domain once it runs on Pods, else LIFNA_DOMAIN. */
    public function siteDomain(): string
    {
        $podDomain = config('lifna.pod.domain');
        if (is_string($podDomain) && $podDomain !== '' && $this->runsOnPods()) {
            return $podDomain;
        }

        return config()->string('lifna.domain');
    }

    public function runsOnPods(): bool
    {
        // A page of sites loads these up front, so asking the database again for each one is left for when it hasn't.
        if ($this->relationLoaded('environments')) {
            $environments = $this->environments->whereInstanceOf(Environment::class);
            if ($environments->every(fn (Environment $env): bool => $env->relationLoaded('server'))) {
                return $this->runsOnPods ??= $environments->contains(fn (Environment $env): bool => $env->server !== null && $env->server->provider !== 'local');
            }
        }

        return $this->runsOnPods ??= $this->environments()
            ->whereHas('server', fn ($q) => $q->where('provider', '!=', 'local'))
            ->exists();
    }

    private function buildSiteUrl(string $hostPrefix): string
    {
        $domain = $this->siteDomain();
        $isLocal = str_ends_with($domain, '.test');
        $scheme = $isLocal ? 'http' : 'https';
        $port = $isLocal ? ':' . config('lifna.local_port') : '';

        return $scheme . '://' . $hostPrefix . '.' . $domain . $port;
    }

    public function isFree(): bool
    {
        return $this->billing_status === 'free';
    }

    public function isBillingExempt(): bool
    {
        return $this->billing_status === 'exempt';
    }

    public function isServerBilled(): bool
    {
        return $this->billing_status === 'server';
    }

    /**
     * On the earlier per-site plan: a trial or a Live plan charged for this one site, with its own visitor and
     * storage allowance. Sites on their owner's server are not, and new sites on Lifna Cloud never are.
     */
    public function usesPerSitePlan(): bool
    {
        return ! $this->isServerBilled() && ! $this->isBillingExempt() && ! $this->isDedicated();
    }

    public function hasActiveBillingEntitlement(): bool
    {
        return in_array($this->billing_status, ['active', 'exempt', 'server'], true);
    }

    public function isInTrialPeriod(): bool
    {
        if ($this->isBillingExempt()) {
            return true;
        }

        if ($this->trial_ends_at === null) {
            return now()->diffInDays($this->created_at, false) < config('lifna.free_trial_days');
        }

        return now()->isBefore($this->trial_ends_at);
    }

    public function isBillingRequired(): bool
    {
        return ! $this->isBillingExempt()
            && ($this->custom_domain !== null || $this->domains()->exists())
            && $this->billing_status === 'free';
    }

    /** Minutes => label for the "Stop previews after" setting. 0 keeps them running. */
    public const PREVIEW_AUTO_STOP_OPTIONS = [
        60 => '1 hour',
        240 => '4 hours',
        480 => '8 hours',
        1440 => '1 day',
        10080 => '7 days',
        0 => 'Keep running',
    ];

    public function previewAutoStopLabel(): string
    {
        return self::PREVIEW_AUTO_STOP_OPTIONS[$this->preview_auto_stop_minutes] ?? "{$this->preview_auto_stop_minutes} minutes";
    }

    public function canAddPreviewEnvironment(): bool
    {
        return $this->preview_env_count < config('lifna.max_preview_environments');
    }

    public function testEnvironmentCount(): int
    {
        if ($this->relationLoaded('environments')) {
            return $this->environments
                ->whereIn('type', ['development', 'preview'])
                ->count();
        }

        return $this->environments()
            ->whereIn('type', ['development', 'preview'])
            ->count();
    }

    public function canAddTestEnvironment(): bool
    {
        return $this->testEnvironmentCount() < config('lifna.max_preview_environments');
    }

    public function hasBunnyCdn(): bool
    {
        return $this->bunny_cdn_enabled && filled($this->bunny_pull_zone_id);
    }

    public function cdnPurgeToken(): string
    {
        $key = config('app.key');
        $key = is_string($key) ? $key : 'lifna';

        return hash_hmac('sha256', 'lifna-cdn-purge:site:' . $this->id, $key);
    }

    public function validCdnPurgeToken(?string $token): bool
    {
        return filled($token) && hash_equals($this->cdnPurgeToken(), $token);
    }

    /** A Pod only answers on the environment's own hostname, so its custom domains have to arrive through the CDN. */
    public function needsCdnForDomains(): bool
    {
        return ! $this->hasBunnyCdn() && $this->runsOnPods();
    }

    public function bunnyDnsTarget(): ?string
    {
        return $this->bunny_cdn_hostname;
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

    public function setRedisPasswordAttribute(?string $value): void
    {
        $this->attributes['redis_password'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getRedisPasswordDecrypted(): ?string
    {
        $encrypted = $this->attributes['redis_password'] ?? null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Exception) {
            return null;
        }
    }

    public function ensureRedisPassword(): string
    {
        $password = $this->getRedisPasswordDecrypted();
        if ($password === null) {
            $password = bin2hex(random_bytes(24));
            $this->redis_password = $password;
            $this->save();
        }

        return $password;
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
