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

test('both scopes offer the paste .env editor', function (): void {
    [$user, $site] = bulkEnvSite();

    $this->actingAs($user)->get(route('sites.env-vars', $site->slug))
        ->assertOk()
        ->assertSee('Paste .env')
        ->assertSee(route('sites.preview-bulk-env-vars', $site->slug), false);

    $this->actingAs($user)->get(route('environments.env-vars', [$site->slug, 'staging']) . '?mode=bulk')
        ->assertOk()
        ->assertSee('Paste variables')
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

    expect($response->json('added.0'))->toMatchArray(['key' => 'MAIN_ONLY', 'note' => 'Overrides main'])
        ->and($response->json('removed.0'))->toMatchArray(['key' => 'SHARED_KEY', 'note' => 'Falls back to project'])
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
    ])->assertRedirect();

    expect($site->fresh()->getEnvVarsDecrypted())->toBe(['ONLY_ONE' => '1']);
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

    $this->actingAs($user)->post(route('environments.bulk-env-vars', [$site->slug, 'staging']), [
        'env_text' => "STAGING_ONLY=new-value\nADDED=1",
    ])->assertRedirect()->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'restarted staging'));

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
