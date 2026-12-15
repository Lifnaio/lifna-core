<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\IntegrationProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

/**
 * A site's connection to a third-party log or performance service. The credential is
 * encrypted at rest; everything in settings is safe to show.
 *
 * @property int $id
 * @property int $site_id
 * @property IntegrationProvider $provider
 * @property bool $enabled
 * @property array<string, mixed>|null $settings
 * @property \Illuminate\Support\Carbon|null $last_tested_at
 * @property bool|null $last_test_ok
 * @property string|null $last_test_message
 */
class SiteIntegration extends Model
{
    /** Logz.io account regions and their HTTPS bulk listeners. */
    public const array LOGZIO_REGIONS = [
        'us' => ['label' => 'US East (Virginia)', 'host' => 'listener.logz.io'],
        'eu' => ['label' => 'Europe (Frankfurt)', 'host' => 'listener-eu.logz.io'],
        'uk' => ['label' => 'Europe (London)', 'host' => 'listener-uk.logz.io'],
        'ca' => ['label' => 'Canada (Central)', 'host' => 'listener-ca.logz.io'],
        'au' => ['label' => 'Asia Pacific (Sydney)', 'host' => 'listener-au.logz.io'],
    ];

    /** Lowest Drupal log level to ship, keyed to its RFC 5424 severity. */
    public const array LOG_LEVELS = [
        'error' => 3,
        'warning' => 4,
        'notice' => 5,
        'info' => 6,
        'debug' => 7,
    ];

    protected $fillable = ['site_id', 'provider', 'enabled', 'settings', 'secret', 'last_tested_at', 'last_test_ok', 'last_test_message'];

    protected $hidden = ['secret'];

    #[\Override]
    protected function casts(): array
    {
        return [
            'provider' => IntegrationProvider::class,
            'enabled' => 'boolean',
            'settings' => 'array',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
        ];
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function setSecretAttribute(?string $value): void
    {
        $this->attributes['secret'] = $value ? Crypt::encryptString($value) : null;
    }

    public function getSecretDecrypted(): ?string
    {
        $encrypted = $this->attributes['secret'] ?? null;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }
        try {
            return Crypt::decryptString($encrypted);
        } catch (\Exception) {
            return null;
        }
    }

    public function maskedSecret(): string
    {
        $secret = $this->getSecretDecrypted() ?? '';

        return $secret === '' ? '' : str_repeat('•', 8) . substr($secret, -4);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    public function logzioRegion(): string
    {
        $region = $this->setting('region');

        return is_string($region) && array_key_exists($region, self::LOGZIO_REGIONS) ? $region : 'us';
    }

    public function logzioMinLevel(): string
    {
        $level = $this->setting('min_level');

        return is_string($level) && array_key_exists($level, self::LOG_LEVELS) ? $level : 'warning';
    }

    public function logzioListenerUrl(): string
    {
        $host = self::LOGZIO_REGIONS[$this->logzioRegion()]['host'];

        return "https://{$host}:8071/?" . http_build_query(['token' => (string) $this->getSecretDecrypted(), 'type' => 'drupal']);
    }

    /** One New Relic application per environment, so production traces never mix with previews. */
    public function newRelicAppName(Site $site, Environment $env): string
    {
        return trim(preg_replace('/[^\pL\pN ._()-]+/u', '', "{$site->name} ({$env->name})") ?? '') ?: "lifna-{$site->slug}-{$env->slug}";
    }
}
