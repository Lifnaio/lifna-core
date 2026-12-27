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

test('variables live in one .env editor in Settings with a site-wide choice in the picker', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']))
        ->assertOk()
        ->assertSee('data-environment-picker', false)
        ->assertSee('<option value="site"', false)
        ->assertSee('data-env-form', false)
        ->assertSee('data-env-text', false)
        ->assertDontSee('Add variable')
        ->assertDontSee('data-variable-row', false);
});

test('the old variables addresses redirect into Settings with the scope picked', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.env-vars', $site->slug))
        ->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'site']));

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']));
});

test('the site-wide scope edits site variables with masked values and says where they go', function (): void {
    [$user, $site] = envVarsSite();
    $mask = App\Services\EnvVariableBulkEditor::MASK;

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'site']))
        ->assertOk()
        ->assertSee('Site-wide variables')
        ->assertSee('SHARED_KEY=' . $mask)
        ->assertSee(route('sites.bulk-env-vars', $site->slug), false)
        ->assertSee(route('sites.export-env-vars', $site->slug), false)
        ->assertSee('Previews built from pull requests get these too')
        ->assertSee(e(json_encode(['SHARED_KEY' => ['Production']])), false)
        ->assertDontSee('data-env-sharing', false)
        ->assertDontSee('project-value');
});

test('an environment shows its own names masked and what it inherits under them', function (): void {
    [$user, $site] = envVarsSite();

    $html = (string) $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertSee("Production's own variables")
        ->assertSee('From site-wide')
        ->assertDontSee('main-value')
        ->assertDontSee('project-value')
        ->getContent();

    [$inherited] = explode('</ul>', explode('data-env-inherited', $html, 2)[1], 2);
    expect($inherited)->toContain('data-env-override="API_URL"')
        ->not->toContain('data-env-override="SHARED_KEY"');
});

test('a child environment flags overrides of its parent in the editor', function (): void {
    [$user, $site, , $staging] = envVarsSite();
    $staging->env_vars = ['MAIN_ONLY' => 'staging-value'];
    $staging->save();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']))
        ->assertOk()
        ->assertSee('From Production')
        ->assertSee(e(json_encode(['SHARED_KEY' => 'Production', 'API_URL' => 'project', 'MAIN_ONLY' => 'Production'])), false)
        ->assertSee('Save and restart staging');

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertSee(e(json_encode(['MAIN_ONLY' => ['staging']])), false);
});

test('a parent that keeps its variables to itself is skipped in the inherited list', function (): void {
    [$user, $site, $main] = envVarsSite();
    $main->update(['env_vars_inheritable' => false]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']))
        ->assertOk()
        ->assertDontSee('From Production')
        ->assertSee('From site-wide');
});

test('previews do not get an environment\'s variables until sharing with previews is switched on', function (): void {
    [$user, $site, $main] = envVarsSite();
    Environment::factory()->for($site)->create([
        'name' => 'pr-7', 'slug' => 'pr-7', 'type' => 'preview', 'deploy_mode' => 'manual', 'source_environment_id' => $main->id,
    ]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'pr-7']))
        ->assertOk()
        ->assertDontSee('From Production')
        ->assertSee('From site-wide');

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertSee('Previews of pull requests');

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'main']), [
        'env_text' => "SHARED_KEY=main-value\nMAIN_ONLY=abc1234",
        'replace' => '1',
        'env_vars_inheritable' => '1',
        'share_env_vars_with_previews' => '1',
    ])->assertSessionHasNoErrors();

    expect($main->fresh()->share_env_vars_with_previews)->toBeTrue();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'pr-7']))
        ->assertSee('From Production');
});

test('the variables tab keeps the Drupal snippet folded under the editor', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertSee('Using them in Drupal')
        ->assertSee('data-env-var-snippet', false)
        ->assertSee("getenv('SHARED_KEY')");
});

test('a manual environment stages saves and offers apply and discard for waiting changes', function (): void {
    [$user, $site, $main] = envVarsSite();
    $main->pending_env_vars = ['SHARED_KEY' => 'main-value', 'MAIN_ONLY' => 'abc1234', 'NEW_KEY' => 'x'];
    $main->save();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertSee('data-env-pending', false)
        ->assertSee('1 change waiting for the next release')
        ->assertSee('NEW_KEY')
        ->assertSee('Save for next release')
        ->assertSee(route('environments.apply-pending-env-vars', [$site->slug, 'main']), false)
        ->assertSee(route('environments.discard-pending-env-vars', [$site->slug, 'main']), false);
});

test('the environment page points to variables in Settings with that environment picked', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']));
});

test('site settings variables open on the production environment, like the environment picker elsewhere', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables']))
        ->assertOk()
        ->assertSee('<option value="main" selected', false);
});

test('the variables editor and its buttons sit together in one card', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertSee('data-env-card', false);
});

test('the variables tab is one column with sharing inside the editor card', function (): void {
    [$user, $site] = envVarsSite();

    $html = (string) $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertDontSee('aria-label="Inherited variables and sharing"', false)
        ->getContent();

    [$form] = explode('</form>', explode('data-env-form', $html, 2)[1], 2);
    expect($form)->toContain('name="env_vars_inheritable"')
        ->toContain('name="share_env_vars_with_previews"')
        ->toContain('data-env-inherited');
});

test('an environment that inherits nothing shows no inherited section', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'main']))
        ->assertOk()
        ->assertSee('None set')
        ->assertDontSee('data-env-inherited', false);
});
