<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Third-party services a site can send its own telemetry to. Add a case, its labels and
 * what it needs in the container or lifna.settings.php to support another provider.
 */
enum IntegrationProvider: string
{
    case Logzio = 'logzio';
    case NewRelic = 'newrelic';

    public const string CATEGORY_LOGS = 'logs';

    public const string CATEGORY_PERFORMANCE = 'performance';

    public function label(): string
    {
        return match ($this) {
            self::Logzio => 'Logz.io',
            self::NewRelic => 'New Relic',
        };
    }

    public function category(): string
    {
        return match ($this) {
            self::Logzio => self::CATEGORY_LOGS,
            self::NewRelic => self::CATEGORY_PERFORMANCE,
        };
    }

    public function secretLabel(): string
    {
        return match ($this) {
            self::Logzio => 'Log shipping token',
            self::NewRelic => 'License key',
        };
    }

    public function secretPattern(): string
    {
        return match ($this) {
            self::Logzio => '/^[A-Za-z0-9]{20,64}$/',
            self::NewRelic => '/^[A-Za-z0-9]{40}$/',
        };
    }

    public function docsUrl(): string
    {
        return match ($this) {
            self::Logzio => 'https://docs.logz.io/docs/user-guide/admin/authentication-tokens/log-shipping-tokens/',
            self::NewRelic => 'https://docs.newrelic.com/docs/apm/agents/manage-apm-agents/configuration/apm-agent-license-key/',
        };
    }

    public function isAvailable(): bool
    {
        return match ($this) {
            self::Logzio => true,
            self::NewRelic => (bool) config('lifna.integrations.new_relic'),
        };
    }

    /**
     * @return list<self>
     */
    public static function forCategory(string $category): array
    {
        return array_values(array_filter(self::cases(), fn (self $provider): bool => $provider->category() === $category));
    }
}
