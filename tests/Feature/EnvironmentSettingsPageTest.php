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

test('environment settings are a section of the environment page and the old address goes there', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertRedirect(route('environments.show', [$site->slug, 'staging']) . '#settings');

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('id="settings"', false)
        ->assertSee('data-environment-settings', false)
        ->assertDontSee('aria-label="Environment sections"', false)
        ->assertDontSee('data-environment-settings-shell', false);
});

test('environment settings list the environment\'s own settings as rows', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSeeInOrder([
            'data-setting="deploy-mode"',
            'data-setting="parent"',
            'data-setting="php-version"',
            'data-setting="custom-domain"',
        ], false)
        ->assertSee('PHP 8.4')
        ->assertDontSee('Ends soon')
        ->assertSee('is deployed straight away.')
        ->assertSee('name="deploy_mode" value="manual"', false)
        ->assertSee(route('environments.parent', [$site->slug, 'staging']), false)
        ->assertSee('<option value="main" selected>Production</option>', false)
        ->assertSee('Delete staging');
});

test('the environment page links to its variables, workers and commands in Settings', function (): void {
    [$user, $site] = settingsSite();

    $response = $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))->assertOk();

    foreach (['variables', 'workers', 'build'] as $tab) {
        $response->assertSee(route('sites.settings', [$site->slug, 'tab' => $tab, 'env' => 'staging']));
    }
});

test('PHP is picked per environment from buttons in its settings, each behind a confirmation', function (): void {
    [$user, $site] = settingsSite();
    $page = route('environments.show', [$site->slug, 'staging']);

    $this->actingAs($user)->get($page)
        ->assertOk()
        ->assertSee('action="' . route('environments.php', [$site->slug, 'staging']) . '"', false)
        ->assertSee('role="group" aria-label="PHP version"', false)
        ->assertSee('<input type="hidden" name="php_version" value="8.5">', false)
        ->assertDontSee('<input type="hidden" name="php_version" value="8.4">', false)
        ->assertDontSee('name="confirm_site_slug"', false);

    $this->actingAs($user)->from($page)
        ->post(route('environments.php', [$site->slug, 'staging']), [
            'php_version' => '8.5',
            'confirm_runtime_change' => '1',
        ])
        ->assertRedirect($page);

    expect($site->environments()->where('slug', 'staging')->value('php_version'))->toBe('8.5');
    expect($site->environments()->where('slug', 'main')->value('php_version'))->toBe('8.4');
    expect($site->fresh()->php_version)->toBe('8.4');
});

test('switching production PHP also moves the site default', function (): void {
    [$user, $site] = settingsSite();

    $this->actingAs($user)
        ->post(route('environments.php', [$site->slug, 'main']), [
            'php_version' => '8.5',
            'confirm_runtime_change' => '1',
        ])
        ->assertRedirect();

    expect($site->environments()->where('slug', 'main')->value('php_version'))->toBe('8.5');
    expect($site->environments()->where('slug', 'staging')->value('php_version'))->toBe('8.4');
    expect($site->fresh()->php_version)->toBe('8.5');
});

test('an environment PHP change needs confirming and a version that environment may pick', function (): void {
    [$user, $site, $main] = settingsSite();
    $main->update(['php_version' => '8.3']);
    $url = route('environments.php', [$site->slug, 'staging']);

    $this->actingAs($user)->post($url, ['php_version' => '8.5'])
        ->assertSessionHasErrors('confirm_runtime_change');
    $this->actingAs($user)->post($url, ['php_version' => '8.3', 'confirm_runtime_change' => '1'])
        ->assertSessionHasErrors('php_version');

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'main']))
        ->assertSee('<input type="hidden" name="php_version" value="8.4">', false)
        ->assertSee("You can't switch back to PHP 8.3 afterwards.");
});

test('only people who can update the site change an environment PHP version', function (): void {
    [, $site] = settingsSite();
    $stranger = User::factory()->create(['account_type' => 'customer']);

    $this->actingAs($stranger)->post(route('environments.php', [$site->slug, 'staging']), [
        'php_version' => '8.5',
        'confirm_runtime_change' => '1',
    ])->assertForbidden();

    expect($site->environments()->where('slug', 'staging')->value('php_version'))->toBe('8.4');
});

test('production settings leave out the parent, domain, data removal and delete', function (): void {
    [$user, $site, $main] = settingsSite();
    $main->update(['php_version' => '8.3']);

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('data-setting="deploy-mode"', false)
        ->assertSee('wait until someone releases them.')
        ->assertSee('Ends soon')
        ->assertDontSee('data-setting="parent"', false)
        ->assertDontSee('data-setting="custom-domain"', false)
        ->assertDontSee('Remove personal data')
        ->assertDontSee('Delete Production');
});

test('a child environment is not offered as its own parent', function (): void {
    [$user, $site, $main, $staging] = settingsSite();
    Environment::factory()->for($site)->create([
        'name' => 'feature', 'slug' => 'feature', 'type' => 'preview', 'source_environment_id' => $staging->id,
    ]);

    $html = (string) $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))->assertOk()->getContent();
    $parentSelect = explode('</select>', explode('id="parent-environment"', $html, 2)[1], 2)[0];

    expect($parentSelect)->toContain('<option value="main"')
        ->not->toContain('<option value="feature"');
});

test('the deploy mode switch on settings changes the mode', function (): void {
    [$user, $site, , $staging] = settingsSite();

    $this->actingAs($user)
        ->from(route('environments.show', [$site->slug, 'staging']))
        ->post(route('deployments.deploy-mode', [$site->slug, 'staging']), ['deploy_mode' => 'manual'])
        ->assertRedirect(route('environments.show', [$site->slug, 'staging']));

    expect($staging->fresh()->deploy_mode)->toBe('manual');
});

test('members who cannot manage the site see the settings disabled, without variables or delete', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create(['agency_id' => $agency->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);
    $env = Environment::factory()->for($site)->create(['slug' => 'staging', 'type' => 'development']);
    $env->env_vars = ['PRIVATE_KEY' => 'abcd9999'];
    $env->save();

    $html = (string) $this->actingAs($member)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertDontSee('PRIVATE_KEY')
        ->assertDontSee('Remove personal data')
        ->assertDontSee('Delete staging')
        ->getContent();

    expect($html)->toMatch('/<button[^>]*name="deploy_mode"[^>]*disabled/s');
});

test('people outside the site cannot open environment settings', function (): void {
    [, $site] = settingsSite();

    $this->actingAs(User::factory()->create())
        ->get(route('environments.show', [$site->slug, 'staging']))
        ->assertForbidden();

    $this->actingAs(User::factory()->create())
        ->get(route('environments.settings', [$site->slug, 'staging']))
        ->assertForbidden();
});
