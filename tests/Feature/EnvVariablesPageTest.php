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

test('project and environment variables share one page with a scope switcher', function (): void {
    [$user, $site, $main, $staging] = envVarsSite();

    foreach ([route('sites.env-vars', $site->slug), route('environments.env-vars', [$site->slug, 'staging'])] as $url) {
        $this->actingAs($user)->get($url)
            ->assertOk()
            ->assertSee('data-env-var-scopes', false)
            ->assertSee(route('sites.env-vars', $site->slug), false)
            ->assertSee(route('environments.env-vars', [$site->slug, 'main']), false)
            ->assertSee(route('environments.env-vars', [$site->slug, 'staging']), false)
            ->assertSee('Save variable');
    }
});

test('project scope shows which environments override a variable', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('sites.env-vars', $site->slug))
        ->assertOk()
        ->assertSee('Project variables')
        ->assertSee('Overridden in main')
        ->assertSee('data-env-var-banner="project"', false)
        ->assertDontSee('project-value');
});

test('environment scope separates its own variables from inherited ones', function (): void {
    [$user, $site] = envVarsSite();

    $html = $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('Set on main')
        ->assertSee('Overrides project')
        ->assertSee('From project')
        ->getContent();

    [$own, $inherited] = explode('data-env-var-list="inherited"', (string) $html);
    expect($own)->toContain('data-env-var-row="SHARED_KEY"')
        ->and($own)->toContain('data-env-var-row="MAIN_ONLY"')
        ->and($inherited)->toContain('data-env-var-row="API_URL"')
        ->and($inherited)->not->toContain('data-env-var-row="SHARED_KEY"')
        ->and($inherited)->toContain(route('sites.reveal-env-var', [$site->slug, 'API_URL']));
});

test('a child environment inherits from its parent environment and links to its reveal route', function (): void {
    [$user, $site] = envVarsSite();

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertSee('From main')
        ->assertSee(route('environments.reveal-env-var', [$site->slug, 'main', 'SHARED_KEY']), false)
        ->assertSee('data-env-var-banner="auto"', false)
        ->assertSee('Saving restarts staging');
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

test('sidebar marks variables active on an environment scope', function (): void {
    [$user, $site] = envVarsSite();

    $html = $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'main']))->assertOk()->getContent();

    $href = preg_quote(route('sites.env-vars', $site->slug), '/');
    expect(preg_match_all('/href="' . $href . '"\s+aria-current="page"/', (string) $html))->toBeGreaterThanOrEqual(1);
});
