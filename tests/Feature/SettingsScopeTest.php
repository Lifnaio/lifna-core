<?php

declare(strict_types=1);

use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteIntegration;
use App\Models\User;

/** @return array{User, Site, Environment, Environment} */
function scopedSite(): array
{
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['name' => 'Acme', 'slug' => 'acme']);
    $main = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'branch' => 'main', 'server_path' => '/srv/acme']);
    $test = Environment::factory()->for($site)->create(['name' => 'develop', 'slug' => 'develop', 'type' => 'development', 'branch' => 'develop', 'server_path' => '/srv/acme-develop']);

    return [$user, $site, $main, $test];
}

test('each settings tab says whether it is site-wide or for one environment', function (string $tab, bool $siteWide, bool $environment): void {
    [$user, $site] = scopedSite();
    $response = $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => $tab]))->assertOk();

    expect(str_contains((string) $response->getContent(), 'data-settings-scope="site"'))->toBe($siteWide)
        ->and(str_contains((string) $response->getContent(), 'data-environment-picker'))->toBe($environment);
})->with([
    'general' => ['plan', true, false],
    'runtime' => ['services', true, false],
    'integrations' => ['email', true, false],
    'access' => ['access', true, false],
    'deployment' => ['build', true, true],
    'variables' => ['variables', false, true],
    'workers' => ['workers', false, true],
]);

test('an overridden variable names where the shared value comes from and how to go back to it', function (): void {
    [$user, $site, , $test] = scopedSite();
    $site->update(['env_vars' => ['MAIL_KEY' => 'shared-secret', 'SITE_KEY' => 'other-secret']]);
    $test->update(['env_vars' => ['MAIL_KEY' => 'own-secret', 'ONLY_HERE' => 'third-secret']]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'develop']))->assertOk()
        ->assertSee('data-env-restore="MAIL_KEY"', false)
        ->assertSee('Use the site-wide value')
        ->assertDontSee('data-env-restore="ONLY_HERE"', false)
        ->assertSee('data-env-override="SITE_KEY"', false)
        ->assertDontSee('shared-secret')->assertDontSee('own-secret')->assertDontSee('other-secret')->assertDontSee('third-secret');
});

test('integrations keep their forms folded until one is asked for', function (): void {
    config(['lifna.integrations.new_relic' => true]);
    [$user, $site] = scopedSite();
    $url = route('sites.settings', [$site->slug, 'tab' => 'email']);

    $html = $this->actingAs($user)->get($url)->assertOk()
        ->assertSee('data-integration-row="logs" data-integration-status="Not connected"', false)
        ->assertSee('data-integration-row="new-relic" data-integration-status="Not connected"', false)
        ->getContent();
    expect(substr_count((string) $html, '<details class="group/integration" open'))->toBe(0)
        ->and(preg_match_all('/<details class="group\/integration"\s*>/', (string) $html))->toBe(3);

    $integration = SiteIntegration::create(['site_id' => $site->id, 'provider' => 'logzio', 'enabled' => true, 'settings' => ['region' => 'us', 'min_level' => 'warning'], 'secret' => str_repeat('t', 28) . 'wxyz']);
    $integration->forceFill(['last_tested_at' => now(), 'last_test_ok' => false, 'last_test_message' => 'Logz.io refused the token.'])->save();

    $this->get($url)->assertOk()
        ->assertSee('data-integration-row="logs" data-integration-status="Last test failed"', false)
        ->assertSee('Logz.io refused the token.')
        ->assertSee('Disconnect')
        ->assertDontSee(str_repeat('t', 28));
});

test('the workers page says what runs on the chosen environment', function (): void {
    [$user, $site] = scopedSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => 'develop']))->assertOk()
        ->assertSeeInOrder(['data-workers-runtime', 'Drupal cron', 'Not running', 'not scheduled on Test'], false)
        ->assertSee('Drupal cron is not running on Test')
        ->assertSee('Add Drupal cron')->assertSee('Add queue worker');
    $this->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => 'main']))->assertOk()
        ->assertSeeInOrder(['data-workers-runtime', 'Drupal cron', 'Every 15 minutes', 'run by Lifna'], false);
});

test('Monitoring says how its open errors relate to the number in the menu', function (): void {
    config(['lifna.error_tracking.enabled' => true]);
    [$user, $site, $main] = scopedSite();
    foreach ([['a', now()], ['b', now()->subDays(3)]] as [$hash, $seen]) {
        ErrorIssue::create([
            'site_id' => $site->id, 'environment_id' => $main->id, 'fingerprint' => str_repeat($hash, 40), 'type' => 'Error', 'message' => 'Broken ' . $hash,
            'latest_event' => [], 'status' => 'open', 'occurrences' => 1, 'first_seen_at' => $seen, 'last_seen_at' => $seen,
        ]);
    }

    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => 'main']))->assertOk()
        ->assertSee('2 open on this environment, 1 seen in the last day. The menu counts only those.');
});

test('the servers list tells unknown figures from zero and counts security copies apart', function (): void {
    [$user, , $main, $test] = scopedSite();
    config(['lifna.pod.enabled' => true]);
    $server = Server::factory()->create(['user_id' => $user->id, 'provider' => 'manual', 'name' => 'atlas-01', 'capacity' => ['cpu_cores' => 4, 'memory_bytes' => 8 * 1024 ** 3, 'memory_used_bytes' => 0]]);
    Environment::query()->update(['server_id' => $server->id]);
    Environment::factory()->for($main->site)->create(['slug' => 'update-core', 'type' => 'update', 'server_id' => $server->id]);

    $this->actingAs($user)->get(route('servers.index'))->assertOk()
        ->assertSeeInOrder(['1 site', '2 environments'])
        ->assertSee('plus 1 security update copy')
        ->assertSee('Not reported')->assertSee('4 cores')
        ->assertSeeInOrder(['0%', 'of 8 GB'])
        ->assertSee('Paid elsewhere');
    expect($test->fresh()?->server_id)->toBe($server->id);
});

test('billing keeps the earlier per-site plan in its own section, and only for accounts on it', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('workspace.billing'))->assertOk()
        ->assertSeeInOrder(['Lifna subscription', 'People', 'Infrastructure', 'Sites billed to you', 'Payment', 'Invoices'])
        ->assertSee('Nobody is charged for by the seat.')
        ->assertDontSee('data-billing-legacy', false);

    Site::factory()->for($user)->create(['billing_status' => 'active']);
    $this->get(route('workspace.billing'))->assertOk()
        ->assertSee('data-billing-legacy', false)->assertSee('Earlier per-site plan');
});
