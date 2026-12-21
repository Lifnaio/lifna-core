<?php

namespace App\Services;

use App\Enums\IntegrationProvider;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteIntegration;
use App\Models\User;
use Illuminate\Support\Facades\Http;

class SiteIntegrationService
{
    public function __construct(private readonly EnvironmentService $environments) {}

    /**
     * @param  array<string, mixed>  $settings
     */
    public function save(Site $site, IntegrationProvider $provider, array $settings, ?string $secret, bool $enabled, ?User $user): SiteIntegration
    {
        $integration = SiteIntegration::firstOrNew(['site_id' => $site->id, 'provider' => $provider->value]);
        $integration->fill(['enabled' => $enabled, 'settings' => $settings]);
        // A blank secret keeps the stored one so the form never has to echo it back.
        if (filled($secret)) {
            $integration->secret = $secret;
            $integration->last_tested_at = null;
            $integration->last_test_ok = null;
            $integration->last_test_message = null;
        }
        $integration->save();

        $this->environments->restartAll($site, "{$provider->label()} settings change", $user);

        return $integration;
    }

    public function disconnect(Site $site, IntegrationProvider $provider, ?User $user): void
    {
        $deleted = $site->integrations()->where('provider', $provider->value)->delete();
        if ($deleted > 0) {
            $this->environments->restartAll($site, "{$provider->label()} disconnected", $user);
        }
    }

    /**
     * Sends one log line from Lifna so the customer can see the token and region work
     * before waiting for their site to log something.
     */
    public function sendTestLog(SiteIntegration $integration): bool
    {
        $site = $integration->site;
        if (! $site instanceof Site) {
            return false;
        }
        $line = json_encode([
            'message' => "Lifna test log for {$site->name}. Drupal logs from this site will arrive with type drupal.",
            'level' => 'info',
            'channel' => 'lifna',
            'site' => $site->slug,
            'source' => 'lifna-test',
        ], JSON_UNESCAPED_SLASHES);

        try {
            $response = Http::timeout(10)
                ->withBody((string) $line, 'application/json')
                ->post($integration->logzioListenerUrl());
            $ok = $response->successful();
            $message = $ok
                ? 'Logz.io accepted a test log. Look for source:lifna-test in Logz.io.'
                : ($response->status() === 401 ? 'Logz.io rejected the token. Check it and the account region.' : "Logz.io answered HTTP {$response->status()}.");
        } catch (\Throwable $e) {
            $ok = false;
            $message = 'Could not reach Logz.io: ' . mb_substr($e->getMessage(), 0, 200);
        }

        $integration->update(['last_tested_at' => now(), 'last_test_ok' => $ok, 'last_test_message' => $message]);

        return $ok;
    }

    /**
     * Env vars the runner's entrypoint turns into PHP agent settings. New Relic reads its
     * license only from INI files, so it can't come from lifna.settings.php.
     *
     * @return array<string, string>
     */
    public function containerEnv(Site $site, Environment $env): array
    {
        if (! IntegrationProvider::NewRelic->isAvailable()) {
            return [];
        }

        $newRelic = $site->activeIntegration(IntegrationProvider::NewRelic);
        if (! $newRelic instanceof SiteIntegration) {
            return [];
        }

        return [
            'LIFNA_NEW_RELIC_LICENSE_KEY' => (string) $newRelic->getSecretDecrypted(),
            'LIFNA_NEW_RELIC_APP_NAME' => $newRelic->newRelicAppName($site, $env),
        ];
    }
}
