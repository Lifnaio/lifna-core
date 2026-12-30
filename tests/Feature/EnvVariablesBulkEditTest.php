<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

function bulkEnvSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'kayak']);
    $site->env_vars = ['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example'];
    $site->save();

    $main = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'deploy_mode' => 'manual']);
    $main->env_vars = ['MAIN_ONLY' => 'abc1234'];
    $main->save();

    $staging = Environment::factory()->for($site)->create([
        'name' => 'staging', 'slug' => 'staging', 'type' => 'development', 'deploy_mode' => 'auto', 'source_environment_id' => $main->id,
    ]);
    $staging->env_vars = ['STAGING_ONLY' => 'old-value', 'DEBUG' => 'true'];
    $staging->save();

    return [$user, $site, $main, $staging];
}

test('both scopes edit variables in one editor', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->followingRedirects()->get(route('sites.settings', [$site->slug, 'vars' => 'site']))
        ->assertOk()
        ->assertSee('data-env-form', false)
        ->assertSee(route('sites.preview-bulk-env-vars', $site->slug), false)
        ->assertSee(route('sites.bulk-env-vars', $site->slug), false);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']))
        ->assertOk()
        ->assertSee('Environments copied from staging')
        ->assertSee('Previews of pull requests')
        ->assertSee(route('environments.bulk-env-vars', [$site->slug, 'staging']), false)
        ->assertDontSee('old-value');
});

test('preview groups pasted variables without returning any value in full', function (): void {
    [$user, $site] = bulkEnvSite();

    $response = $this->actingAs($user)->postJson(route('sites.preview-bulk-env-vars', $site->slug), [
        'env_text' => "SHARED_KEY=project-value\nAPI_URL=https://new.example\nNEW_SECRET=supersecret-9876",
        'replace' => false,
    ])->assertOk();

    expect(array_column($response->json('added'), 'key'))->toBe(['NEW_SECRET'])
        ->and(array_column($response->json('changed'), 'key'))->toBe(['API_URL'])
        ->and(array_column($response->json('unchanged'), 'key'))->toBe(['SHARED_KEY'])
        ->and($response->json('removed'))->toBe([])
        ->and($response->json('change_count'))->toBe(2)
        ->and($response->json('result'))->toBeNull()
        ->and($response->getContent())->not->toContain('supersecret')
        ->and($response->getContent())->not->toContain('new.example')
        ->and($response->json('added.0.masked'))->toBe('••••9876');
});

test('environment preview notes overrides and what a removal falls back to', function (): void {
    [$user, $site] = bulkEnvSite();
    $staging = Environment::where('slug', 'staging')->first();
    $staging->env_vars = ['SHARED_KEY' => 'staging-value', 'DEBUG' => 'true'];
    $staging->save();

    $response = $this->actingAs($user)->postJson(route('environments.preview-bulk-env-vars', [$site->slug, 'staging']), [
        'env_text' => "MAIN_ONLY=staging-copy\nDEBUG=true",
        'replace' => true,
    ])->assertOk();

    expect($response->json('added.0'))->toMatchArray(['key' => 'MAIN_ONLY', 'note' => 'Overrides Production'])
        ->and($response->json('removed.0'))->toMatchArray(['key' => 'SHARED_KEY', 'note' => 'Falls back to site-wide'])
        ->and(array_column($response->json('unchanged'), 'key'))->toBe(['DEBUG']);
});

test('preview reports line errors', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->postJson(route('sites.preview-bulk-env-vars', $site->slug), ['env_text' => "OK=1\nbad line"])
        ->assertOk()
        ->assertJsonPath('errors.0.line', 2)
        ->assertJsonPath('change_count', 1);
});

test('saving merges pasted variables into the project by default', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => "# from my .env\nAPI_URL=https://new.example\nNEW_KEY=\"quoted value\"",
    ])->assertRedirect()->assertSessionHas('success', fn (string $m): bool => str_contains($m, '1 added, 1 changed'));

    expect($site->fresh()->getEnvVarsDecrypted())->toBe([
        'SHARED_KEY' => 'project-value',
        'API_URL' => 'https://new.example',
        'NEW_KEY' => 'quoted value',
    ]);
});

test('replace mode removes project variables that are not pasted', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => 'ONLY_ONE=1',
        'replace' => '1',
        'confirm_removals' => '1',
    ])->assertRedirect();

    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['ONLY_ONE' => '1']);
});

test('removing variables needs an explicit confirmation', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => 'ONLY_ONE=1',
        'replace' => '1',
    ])->assertSessionHasErrors('confirm_removals', null, 'bulk');

    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example']);
});

test('a masked line keeps its saved value', function (): void {
    [$user, $site] = bulkEnvSite();
    $mask = App\Services\EnvVariableBulkEditor::MASK;

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => "SHARED_KEY={$mask}\nAPI_URL=https://new.example",
        'replace' => '1',
    ])->assertSessionHasNoErrors('bulk');

    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['SHARED_KEY' => 'project-value', 'API_URL' => 'https://new.example']);
});

test('a masked line for a variable with no saved value asks for the value', function (): void {
    [$user, $site] = bulkEnvSite();
    $mask = App\Services\EnvVariableBulkEditor::MASK;

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => "SHARED_KEY={$mask}\nAPI_URL={$mask}\nBRAND_NEW={$mask}",
        'replace' => '1',
    ])->assertSessionHasErrorsIn('bulk');

    expect(session('errors')->getBag('bulk')->first())->toBe('Line 3: BRAND_NEW has no saved value yet, so type its value.');

    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example']);
});

test('a paste with errors saves nothing and does not flash the pasted text', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), [
        'env_text' => "GOOD_SECRET=leakme123\nlower=nope",
    ])->assertRedirect()->assertSessionHasErrorsIn('bulk')->assertSessionMissing('_old_input');

    expect($site->fresh()->getEnvVarsDecrypted())->not->toHaveKey('GOOD_SECRET');
});

test('an auto environment applies a bulk edit with one restart and one action', function (): void {
    [$user, $site, , $staging] = bulkEnvSite();
    $staging->update(['server_path' => 'lifna-kayak-staging-data']);

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'staging']), [
        'env_text' => "STAGING_ONLY=new-value\nADDED=1",
    ])->assertRedirect()->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'staging is restarting'));

    expect($staging->fresh()->getEnvVarsDecrypted())->toBe(['STAGING_ONLY' => 'new-value', 'DEBUG' => 'true', 'ADDED' => '1'])
        ->and(Action::where('environment_id', $staging->id)->where('type', 'env_var_change')->count())->toBe(1);
});

test('a manual environment stages a bulk edit on top of earlier staged changes', function (): void {
    [$user, $site, $main] = bulkEnvSite();
    $main->pending_env_vars = ['MAIN_ONLY' => 'abc1234', 'STAGED_EARLIER' => 'x'];
    $main->save();

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'main']), [
        'env_text' => 'BULK_KEY=y',
    ])->assertRedirect()->assertSessionHas('success', fn (string $m): bool => str_starts_with($m, 'Staged 1 added'));

    $main->refresh();
    expect($main->getEnvVarsDecrypted())->toBe(['MAIN_ONLY' => 'abc1234'])
        ->and($main->getPendingEnvVarsDecrypted())->toBe(['MAIN_ONLY' => 'abc1234', 'STAGED_EARLIER' => 'x', 'BULK_KEY' => 'y']);
});

test('a paste identical to what is set changes nothing', function (): void {
    [$user, $site, , $staging] = bulkEnvSite();

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'staging']), ['env_text' => 'DEBUG=true'])
        ->assertSessionHas('success', fn (string $m): bool => str_starts_with($m, 'Nothing to change'));

    expect(Action::where('environment_id', $staging->id)->count())->toBe(0);
});

test('people who cannot update the site cannot bulk edit or preview', function (): void {
    [, $site] = bulkEnvSite();
    $stranger = User::factory()->create(['account_type' => 'customer']);

    $this->actingAs($stranger)->post(route('sites.bulk-env-vars', $site->slug), ['env_text' => 'X=1'])->assertForbidden();
    $this->actingAs($stranger)->postJson(route('environments.preview-bulk-env-vars', [$site->slug, 'staging']), ['env_text' => 'X=1'])->assertForbidden();

    expect($site->fresh()->getEnvVarsDecrypted())->not->toHaveKey('X');
});

test('the editor shows current names behind a reveal button but no values', function (): void {
    [$user, $site] = bulkEnvSite();

    $mask = App\Services\EnvVariableBulkEditor::MASK;

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'staging']))
        ->assertOk()
        ->assertSee('data-env-reveal', false)
        ->assertSee('Reveal values')
        ->assertSee(route('environments.export-env-vars', [$site->slug, 'staging']), false)
        ->assertSee('STAGING_ONLY=' . $mask)
        ->assertSee('DEBUG=' . $mask)
        ->assertDontSee('old-value');
});

test('an environment with no variables of its own has nothing to reveal', function (): void {
    [$user, $site] = bulkEnvSite();
    Environment::factory()->for($site)->create(['name' => 'empty', 'slug' => 'empty', 'deploy_mode' => 'auto']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'empty']))
        ->assertOk()
        ->assertDontSee('data-env-reveal', false)
        ->assertSee('name="replace" value="1"', false);
});

test('reveal returns the scope as .env text', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->getJson(route('sites.export-env-vars', $site->slug))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertExactJson(['text' => "SHARED_KEY=project-value\nAPI_URL=https://api.example", 'values' => ['SHARED_KEY' => 'project-value', 'API_URL' => 'https://api.example']]);

    $this->actingAs($user)->getJson(route('environments.export-env-vars', [$site->slug, 'staging']))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private')
        ->assertExactJson(['text' => "STAGING_ONLY=old-value\nDEBUG=true", 'values' => ['STAGING_ONLY' => 'old-value', 'DEBUG' => 'true']]);
});

test('reveal on a manual environment returns the staged values so edits stack', function (): void {
    [$user, $site, $main] = bulkEnvSite();
    $main->pending_env_vars = ['MAIN_ONLY' => 'abc1234', 'STAGED' => 'two words'];
    $main->save();

    $this->actingAs($user)->getJson(route('environments.export-env-vars', [$site->slug, 'main']))
        ->assertOk()
        ->assertExactJson(['text' => "MAIN_ONLY=abc1234\nSTAGED=\"two words\"", 'values' => ['MAIN_ONLY' => 'abc1234', 'STAGED' => 'two words']]);
});

test('people who cannot update the site cannot reveal', function (): void {
    [, $site] = bulkEnvSite();
    $stranger = User::factory()->create(['account_type' => 'customer']);

    $this->actingAs($stranger)->getJson(route('sites.export-env-vars', $site->slug))->assertForbidden();
    $this->actingAs($stranger)->getJson(route('environments.export-env-vars', [$site->slug, 'staging']))->assertForbidden();
});

test('clearing a revealed editor removes every variable', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('sites.bulk-env-vars', $site->slug), ['env_text' => '', 'replace' => '1', 'confirm_removals' => '1'])
        ->assertSessionHas('success', fn (string $m): bool => str_contains($m, '2 removed'));

    expect($site->fresh()->getEnvVarsDecrypted())->toBe([]);
});

test('saving can stop other environments inheriting an environment\'s variables', function (): void {
    [$user, $site, $main] = bulkEnvSite();

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'main']), ['env_text' => '', 'env_vars_inheritable' => '0'])
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'stop inheriting'));

    expect($main->fresh()->env_vars_inheritable)->toBeFalse()
        ->and($main->fresh()->getEnvVarsDecrypted())->toBe(['MAIN_ONLY' => 'abc1234'])
        ->and(Environment::where('slug', 'staging')->first()->resolvedEnvVars())->not->toHaveKey('MAIN_ONLY');
});

test('the sharing toggle saves alongside variable changes', function (): void {
    [$user, $site, , $staging] = bulkEnvSite();
    $staging->update(['env_vars_inheritable' => false]);

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'staging']), [
        'env_text' => 'NEW_ONE=1', 'env_vars_inheritable' => '1',
    ])->assertSessionHas('success', fn (string $m): bool => str_contains($m, '1 added') && str_contains($m, 'now inherit'));

    expect($staging->fresh()->env_vars_inheritable)->toBeTrue()
        ->and($staging->fresh()->getEnvVarsDecrypted())->toHaveKey('NEW_ONE');
});

test('an empty save with the toggle unchanged asks for a line', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'staging']), ['env_text' => '', 'env_vars_inheritable' => '1'])
        ->assertSessionHasErrors('env_text', null, 'bulk');
});
