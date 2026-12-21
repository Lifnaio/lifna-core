<?php

use App\Enums\IntegrationProvider;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteIntegration;
use App\Models\User;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteSettingsGenerator;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

const LOGZIO_TOKEN = 'abcdefghijKLMNOPQRSTuvwxyz123456';
const NEW_RELIC_KEY = 'eu01xx0123456789abcdef0123456789abcdNRAL';

function integrationSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'canoe', 'name' => 'Canoe', 'email_use_platform_relay' => false]);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'server_path' => '/srv/lifna/canoe/main']);

    return [$user, $site, $env];
}

test('site settings show the log shipping and performance cards', function (): void {
    config(['lifna.integrations.new_relic' => true]);
    [$user, $site] = integrationSite();

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Log shipping')
        ->assertSee('Connect Logz.io')
        ->assertSee('Connect New Relic');
});

test('connecting Logz.io stores the token encrypted and restarts environments', function (): void {
    [$user, $site] = integrationSite();

    $this->actingAs($user)->put(route('sites.integrations.update', [$site->slug, 'logzio']), [
        'secret' => ' ' . LOGZIO_TOKEN . ' ',
        'region' => 'eu',
        'min_level' => 'notice',
    ])->assertRedirect(route('sites.settings', $site->slug) . '#logs');

    $integration = SiteIntegration::where('site_id', $site->id)->sole();
    $stored = DB::table('site_integrations')->where('id', $integration->id)->value('secret');

    expect($integration->provider)->toBe(IntegrationProvider::Logzio)
        ->and($integration->getSecretDecrypted())->toBe(LOGZIO_TOKEN)
        ->and($stored)->not->toContain(LOGZIO_TOKEN)
        ->and($integration->logzioListenerUrl())->toBe('https://listener-eu.logz.io:8071/?token=' . LOGZIO_TOKEN . '&type=drupal')
        ->and($site->actions()->where('type', 'restart')->exists())->toBeTrue();
});

test('a blank token keeps the saved one when settings change', function (): void {
    [$user, $site] = integrationSite();
    SiteIntegration::create(['site_id' => $site->id, 'provider' => 'logzio', 'settings' => ['region' => 'us', 'min_level' => 'warning'], 'secret' => LOGZIO_TOKEN]);

    $this->actingAs($user)->put(route('sites.integrations.update', [$site->slug, 'logzio']), [
        'secret' => '', 'region' => 'uk', 'min_level' => 'error', 'enabled' => '1',
    ])->assertSessionHasNoErrors();

    $integration = SiteIntegration::where('site_id', $site->id)->sole();
    expect($integration->getSecretDecrypted())->toBe(LOGZIO_TOKEN)
        ->and($integration->logzioRegion())->toBe('uk')
        ->and($integration->logzioMinLevel())->toBe('error');
});

test('a new integration needs a well-formed credential', function (): void {
    config(['lifna.integrations.new_relic' => true]);
    [$user, $site] = integrationSite();

    $this->actingAs($user)->put(route('sites.integrations.update', [$site->slug, 'logzio']), ['secret' => '', 'region' => 'us', 'min_level' => 'warning'])
        ->assertSessionHasErrors('secret');
    $this->actingAs($user)->put(route('sites.integrations.update', [$site->slug, 'newrelic']), ['secret' => 'too-short'])
        ->assertSessionHasErrors('secret');

    expect(SiteIntegration::count())->toBe(0);
});

test('people who cannot change the site cannot connect integrations', function (): void {
    [, $site] = integrationSite();

    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->put(route('sites.integrations.update', [$site->slug, 'newrelic']), ['secret' => NEW_RELIC_KEY])
        ->assertForbidden();
});

test('disconnecting removes the integration', function (): void {
    [$user, $site] = integrationSite();
    SiteIntegration::create(['site_id' => $site->id, 'provider' => 'newrelic', 'secret' => NEW_RELIC_KEY]);

    $this->actingAs($user)->delete(route('sites.integrations.destroy', [$site->slug, 'newrelic']))->assertRedirect();

    expect(SiteIntegration::count())->toBe(0);
});

test('lifna.settings.php ships Drupal logs to Logz.io only while connected and enabled', function (): void {
    [, $site, $env] = integrationSite();
    $generate = fn (): string => (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));

    expect($generate())->not->toContain('log-shipper');

    $integration = SiteIntegration::create(['site_id' => $site->id, 'provider' => 'logzio', 'settings' => ['region' => 'au', 'min_level' => 'error'], 'secret' => LOGZIO_TOKEN]);
    $out = $generate();

    expect($out)->toContain("require_once '/usr/local/share/lifna/log-shipper/shipper.php'")
        ->and($out)->toContain('listener-au.logz.io:8071')
        ->and($out)->toContain("'min_severity' => 3")
        ->and($out)->toContain("'environment' => 'main'")
        ->and($out)->toContain('shipper.services.yml');

    $integration->update(['enabled' => false]);
    expect($generate())->not->toContain('log-shipper');
});

test('New Relic reaches the container as env vars, one app per environment', function (): void {
    config(['lifna.integrations.new_relic' => true]);
    [, $site, $env] = integrationSite();

    expect((new RealSiteProvisioningService)->runtimeSpec($site, $env)['env'])->not->toHaveKey('LIFNA_NEW_RELIC_LICENSE_KEY');

    SiteIntegration::create(['site_id' => $site->id, 'provider' => 'newrelic', 'secret' => NEW_RELIC_KEY]);
    $vars = (new RealSiteProvisioningService)->runtimeSpec($site->fresh(), $env)['env'];

    expect($vars['LIFNA_NEW_RELIC_LICENSE_KEY'])->toBe(NEW_RELIC_KEY)
        ->and($vars['LIFNA_NEW_RELIC_APP_NAME'])->toBe('Canoe (main)');
});

test('New Relic is hidden and cannot be connected while it is switched off', function (): void {
    config(['lifna.integrations.new_relic' => false]);
    [$user, $site] = integrationSite();

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Connect Logz.io')
        ->assertDontSee('Connect New Relic');

    $this->actingAs($user)->put(route('sites.integrations.update', [$site->slug, 'newrelic']), ['secret' => NEW_RELIC_KEY])
        ->assertNotFound();

    expect(IntegrationProvider::NewRelic->isAvailable())->toBeFalse()
        ->and(IntegrationProvider::Logzio->isAvailable())->toBeTrue()
        ->and(SiteIntegration::count())->toBe(0);
});

test('a saved New Relic key stays out of containers while New Relic is switched off', function (): void {
    config(['lifna.integrations.new_relic' => false]);
    [, $site, $env] = integrationSite();
    SiteIntegration::create(['site_id' => $site->id, 'provider' => 'newrelic', 'secret' => NEW_RELIC_KEY]);

    expect((new RealSiteProvisioningService)->runtimeSpec($site->fresh(), $env)['env'])->not->toHaveKey('LIFNA_NEW_RELIC_LICENSE_KEY');
});

test('sending a test log reports what Logz.io answered', function (): void {
    [$user, $site] = integrationSite();
    $integration = SiteIntegration::create(['site_id' => $site->id, 'provider' => 'logzio', 'settings' => ['region' => 'us'], 'secret' => LOGZIO_TOKEN]);

    Http::fake(['listener.logz.io:8071/*' => Http::sequence()->push('', 200)->push('', 401)]);
    $this->actingAs($user)->post(route('sites.integrations.test', [$site->slug, 'logzio']))->assertSessionHas('success');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'token=' . LOGZIO_TOKEN) && str_contains($request->body(), 'lifna-test'));
    expect($integration->fresh()->last_test_ok)->toBeTrue();

    $this->actingAs($user)->post(route('sites.integrations.test', [$site->slug, 'logzio']))->assertSessionHas('error');
    expect($integration->fresh()->last_test_ok)->toBeFalse()
        ->and($integration->fresh()->last_test_message)->toContain('rejected the token');
});
