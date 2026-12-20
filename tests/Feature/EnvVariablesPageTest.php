<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

function envVarsSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'canoe']);
    $site->env_vars = ['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example'];
    $site->save();

    $main = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'deploy_mode' => 'manual']);
    $main->env_vars = ['SHARED_KEY' => 'main-value', 'MAIN_ONLY' => 'abc1234'];
    $main->save();

    $staging = Environment::factory()->for($site)->create([
        'name' => 'staging', 'slug' => 'staging', 'type' => 'development', 'deploy_mode' => 'auto', 'source_environment_id' => $main->id,
    ]);

    return [$user, $site, $main, $staging];
}

test('environment variables have a scope switcher whose project tab opens site settings', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('data-env-var-scopes', false)
        ->assertSee(route('sites.settings', $site->slug) . '#variables', false)
        ->assertSee(route('environments.env-vars', [$site->slug, 'main']), false)
        ->assertSee('data-env-form', false);
});

test('the old project variables address redirects to site settings', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.env-vars', $site->slug))
        ->assertRedirect(route('sites.settings', $site->slug) . '#variables');
});

test('site settings edit project variables and link to each environment to override them', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'vars' => 'site']))
        ->assertOk()
        ->assertSee('id="variables"', false)
        ->assertSee('Project variables')
        ->assertSee(route('sites.bulk-env-vars', $site->slug), false)
        ->assertSee(route('sites.export-env-vars', $site->slug), false)
        ->assertSee('Override per environment')
        ->assertSee(route('environments.env-vars', [$site->slug, 'staging']), false)
        ->assertDontSee('project-value');
});

test('project scope flags which environments override a variable', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'vars' => 'site']))
        ->assertOk()
        ->assertSee('Project variables')
        ->assertSee(e(json_encode(['SHARED_KEY' => ['main']])), false)
        ->assertDontSee('data-env-sharing', false)
        ->assertDontSee('project-value');
});

test('environment scope shows its own names in the locked editor and inherited ones below it', function (): void {
    [$user, $site] = envVarsSite();

    $html = (string) $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('Variables on main')
        ->assertSee('From project')
        ->assertDontSee('main-value')
        ->assertDontSee('project-value')
        ->getContent();

    [, $locked] = explode('data-env-locked', $html, 2);
    [$inherited] = explode('data-env-locked', explode('data-env-inherited', $html, 2)[1], 2);
    expect($locked)->toContain('SHARED_KEY')->toContain('MAIN_ONLY')
        ->and($inherited)->toContain('data-env-inherited-row="API_URL"')
        ->and($inherited)->not->toContain('data-env-inherited-row="SHARED_KEY"');
});

test('a child environment flags overrides of its parent in the editor', function (): void {
    [$user, $site, , $staging] = envVarsSite();
    $staging->env_vars = ['MAIN_ONLY' => 'staging-value'];
    $staging->save();

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('From main')
        ->assertSee(e(json_encode(['SHARED_KEY' => 'main', 'API_URL' => 'project', 'MAIN_ONLY' => 'main'])), false)
        ->assertSee('Saving restarts staging');

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'main']))
        ->assertSee(e(json_encode(['MAIN_ONLY' => ['staging']])), false)
        ->assertSee('staging uses these unless it sets its own value.');
});

test('a parent that keeps its variables to itself is skipped in the editor', function (): void {
    [$user, $site, $main] = envVarsSite();
    $main->update(['env_vars_inheritable' => false]);

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertDontSee('From main')
        ->assertSee('From project');
});

test('the variables page drops the side column and shows the Drupal snippet under the editor', function (): void {
    [$user, $site] = envVarsSite();

    $html = (string) $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertDontSee('How inheritance works')
        ->assertDontSee('Flags in the editor')
        ->assertSee('Using them in Drupal')
        ->getContent();

    expect(strpos($html, 'data-env-form'))->toBeLessThan(strpos($html, 'data-env-var-snippet'));
});

test('manual deploy environments explain staging and offer apply for pending changes', function (): void {
    [$user, $site, $main] = envVarsSite();
    $main->pending_env_vars = ['SHARED_KEY' => 'main-value', 'MAIN_ONLY' => 'abc1234', 'NEW_KEY' => 'x'];
    $main->save();

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('data-env-var-banner="staged"', false)
        ->assertSee('Changes waiting to be applied')
        ->assertSee('+ NEW_KEY')
        ->assertSee(route('environments.apply-pending-env-vars', [$site->slug, 'main']), false);
});

test('environment page links to the variables page instead of opening a modal', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('href="' . route('environments.env-vars', [$site->slug, 'staging']) . '"', false)
        ->assertDontSee('data-feature-modal-url="' . route('environments.env-vars', [$site->slug, 'staging']) . '"', false);
});

test('variables are reached from settings rather than the sidebar', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.usage', $site->slug))
        ->assertOk()
        ->assertDontSee('href="' . route('sites.env-vars', $site->slug) . '"', false);

    $this->actingAs($user)->get(route('environments.settings', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee(route('environments.env-vars', [$site->slug, 'main']), false);
});

test('the settings variables table lists site-wide variables with masked values and row actions', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('data-variable-row="API_URL"', false)
        ->assertSee('data-variable-row="SHARED_KEY"', false)
        ->assertSee(route('sites.reveal-env-var', [$site->slug, 'API_URL']), false)
        ->assertSee(route('sites.delete-env-var', [$site->slug, 'API_URL']), false)
        ->assertSee(route('sites.set-env-var', $site->slug), false)
        ->assertSee('Paste a .env file')
        ->assertDontSee('project-value');
});

test('the settings variables table shows an environment with what it inherits and lets it override', function (): void {
    [$user, $site] = envVarsSite();

    $html = (string) $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'vars' => 'staging']))
        ->assertOk()
        ->assertSee('data-variable-row="MAIN_ONLY"', false)
        ->assertSee('data-variable-row="API_URL"', false)
        ->assertSee(route('environments.set-env-var', [$site->slug, 'staging']), false)
        ->assertSee(route('environments.env-vars', [$site->slug, 'staging']), false)
        ->assertDontSee('main-value')
        ->getContent();

    expect($html)->toContain('data-variable-edit="API_URL"')->toContain('Override on');
});

test('the settings variables table offers apply and discard for staged production changes', function (): void {
    [$user, $site, $main] = envVarsSite();
    $main->update(['deploy_mode' => 'manual']);
    $main->pending_env_vars = ['SHARED_KEY' => 'changed', 'MAIN_ONLY' => 'abc1234', 'NEW_ONE' => 'x'];
    $main->save();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'vars' => 'main']))
        ->assertOk()
        ->assertSee('data-variables-pending', false)
        ->assertSee('Changed, waiting for release')
        ->assertSee('Added, waiting for release')
        ->assertSee(route('environments.apply-pending-env-vars', [$site->slug, 'main']), false)
        ->assertSee(route('environments.discard-pending-env-vars', [$site->slug, 'main']), false);
});

test('site settings variables open on the production environment, like the environment picker elsewhere', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables']))
        ->assertOk()
        ->assertSee('<option value="main" selected', false);
});
