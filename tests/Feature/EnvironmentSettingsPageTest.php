<?php

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

function settingsSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'canoe', 'php_version' => '8.4']);
    $site->env_vars = ['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example'];
    $site->save();

    $main = Environment::factory()->for($site)->create([
        'name' => 'main', 'slug' => 'main', 'type' => 'production', 'branch' => 'main', 'deploy_mode' => 'manual',
    ]);
    $main->env_vars = ['SHARED_KEY' => 'main-value'];
    $main->save();

    $staging = Environment::factory()->for($site)->create([
        'name' => 'staging', 'slug' => 'staging', 'type' => 'development', 'branch' => 'staging',
        'deploy_mode' => 'auto', 'source_environment_id' => $main->id,
    ]);
    $staging->env_vars = ['STAGING_ONLY' => 'staging-secret-1234', 'DEBUG' => 'true'];
    $staging->save();

    return [$user, $site, $main, $staging];
}

test('the environment page has a settings tab', function (): void {
    [$user, $site, , $staging] = settingsSite();

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('data-settings-tab', false)
        ->assertSee('href="' . route('environments.settings', [$site->slug, 'staging']) . '"', false)
        ->assertDontSee('Danger zone')
        ->assertDontSee('Switch to manual');
});

test('the settings page keeps the environment tabs with settings marked current', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('aria-label="Environment sections"', false)
        ->assertSee('href="' . route('environments.show', [$site->slug, 'staging']) . '"', false)
        ->assertSeeInOrder(['aria-current="page"', 'data-settings-tab'], false);
});

test('settings list every environment setting as a row', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSeeInOrder([
            'data-setting="deploy-mode"',
            'data-setting="php-version"',
            'data-setting="parent"',
            'data-setting="commands"',
            'data-setting="workers"',
            'data-setting="variables"',
            'data-setting="custom-domain"',
        ], false)
        ->assertSee('PHP 8.4')
        ->assertDontSee('Ends soon')
        ->assertSee('goes live straight away.')
        ->assertSee('name="deploy_mode" value="manual"', false)
        ->assertSee(route('environments.commands', [$site->slug, 'staging']), false)
        ->assertSee(route('environments.workers', [$site->slug, 'staging']), false)
        ->assertSee(route('environments.parent', [$site->slug, 'staging']), false)
        ->assertSee('<option value="main" selected>main</option>', false)
        ->assertSee('Danger zone');
});

test('settings show own and inherited environment variables masked', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('data-env-var="STAGING_ONLY"', false)
        ->assertSee('data-env-var="SHARED_KEY"', false)
        ->assertSee('data-env-var="API_URL"', false)
        ->assertSee('From main')
        ->assertSee('From project')
        ->assertSee('••••1234')
        ->assertDontSee('staging-secret-1234')
        ->assertDontSee('••••true')
        ->assertSee('••••••••')
        ->assertDontSee('main-value')
        ->assertSee('2 set on staging')
        ->assertSee(route('environments.env-vars', [$site->slug, 'staging']), false);
});

test('production settings leave out the parent, domain and danger zone', function (): void {
    [$user, $site] = settingsSite();
    $site->update(['php_version' => '8.3']);

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('data-setting="deploy-mode"', false)
        ->assertSee('wait in a queue until someone deploys them.')
        ->assertSee('Ends soon')
        ->assertDontSee('data-setting="parent"', false)
        ->assertDontSee('data-setting="custom-domain"', false)
        ->assertDontSee('Danger zone');
});

test('a child environment is not offered as its own parent', function (): void {
    [$user, $site, $main, $staging] = settingsSite();
    Environment::factory()->for($site)->create([
        'name' => 'feature', 'slug' => 'feature', 'type' => 'preview', 'source_environment_id' => $staging->id,
    ]);

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertDontSee('<option value="feature"', false);
});

test('the deploy mode switch on settings changes the mode', function (): void {
    [$user, $site, , $staging] = settingsSite();

    $this->actingAs($user)
        ->from(route('environments.settings', [$site->slug, 'staging']))
        ->post(route('deployments.deploy-mode', [$site->slug, 'staging']), ['deploy_mode' => 'manual'])
        ->assertRedirect(route('environments.settings', [$site->slug, 'staging']));

    expect($staging->fresh()->deploy_mode)->toBe('manual');
});

test('members who cannot manage the site see settings read-only without variables', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create(['agency_id' => $agency->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);
    $env = Environment::factory()->for($site)->create(['slug' => 'staging', 'type' => 'development']);
    $env->env_vars = ['PRIVATE_KEY' => 'abcd9999'];
    $env->save();

    $this->actingAs($member)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('Only the site owner and agency admins can change these settings.')
        ->assertDontSee('PRIVATE_KEY')
        ->assertDontSee('Danger zone');
});

test('people outside the site cannot open environment settings', function (): void {
    [, $site] = settingsSite();

    $this->actingAs(User::factory()->create())
        ->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertForbidden();
});

test('environment settings share the site settings nav, with environment sections in page and site sections linked', function (): void {
    [$user, $site] = settingsSite();

    $response = $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('aria-label="Settings sections"', false)
        ->assertSee('data-settings-scope="environment"', false)
        ->assertSeeInOrder(['data-settings-nav-scope="environment"', 'data-settings-nav-scope="site"'], false)
        ->assertSee('<option value="' . route('environments.settings', [$site->slug, 'main']) . '"', false)
        ->assertSee(route('sites.settings', ['slug' => $site->slug, 'environment' => 'staging']) . '#runtime', false);

    foreach (['general', 'build-and-deploy', 'workers', 'variables', 'custom-domain', 'danger-zone'] as $section) {
        expect($response->getContent())
            ->toContain('href="#' . $section . '"')
            ->toContain('id="' . $section . '"');
    }
});

test('changing PHP from environment settings opens site settings with that environment kept in the nav', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('sites.settings', ['slug' => $site->slug, 'environment' => 'staging']))
        ->assertOk()
        ->assertSee('data-settings-scope="site"', false)
        ->assertSee('id="runtime"', false)
        ->assertSee('href="' . route('environments.settings', [$site->slug, 'staging']) . '#variables"', false)
        ->assertSee('<option value="' . route('environments.settings', [$site->slug, 'staging']) . '" selected>staging</option>', false);
});

test('site settings point the environment nav at production by default', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('href="' . route('environments.settings', [$site->slug, 'main']) . '#general"', false)
        ->assertDontSee('Danger zone');
});

test('members who cannot manage the site see no site-wide settings links', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create(['agency_id' => $agency->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);
    Environment::factory()->for($site)->create(['slug' => 'staging', 'type' => 'development']);

    $this->actingAs($member)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertOk()
        ->assertDontSee('data-settings-nav-scope="site"', false)
        ->assertDontSee(route('sites.settings', ['slug' => $site->slug, 'environment' => 'staging']), false);
});
