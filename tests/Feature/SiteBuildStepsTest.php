<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function buildStepsSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'status' => 'active',
    ]);

    return [$user, $site, $env];
}

function saveBuildSteps(User $user, Site $site, array $scripts): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->put(route('sites.build-steps.update', $site->slug), ['build_steps' => $scripts]);
}

test('build settings show the site-wide build steps for the picked environment\'s type', function (): void {
    [$user, $site] = buildStepsSite();
    $site->update(['build_steps' => ['preview' => "# Theme\ncd web/themes/custom/settle && npm run css"]]);
    Environment::factory()->for($site)->create(['type' => 'preview', 'slug' => 'pr-3', 'name' => 'pr-3', 'source_environment_id' => $site->environments()->first()->id]);

    $this->actingAs($user)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => 'pr-3']))
        ->assertOk()
        ->assertSee('Site-wide build steps')
        ->assertSee('Shared by every preview.')
        ->assertSee('data-command-editor="site_build_steps"', false)
        ->assertSee('name="build_steps"', false)
        ->assertSee('cd web/themes/custom/settle &amp;&amp; npm run css', false)
        ->assertDontSee('Add build command');
});

test('saving build settings stores the environment\'s commands and its type\'s steps together', function (): void {
    [$user, $site, $env] = buildStepsSite();

    $this->actingAs($user)->put(route('sites.build-settings.update', $site->slug), [
        'env' => $env->slug,
        'build_commands' => Environment::DEFAULT_BUILD_COMMANDS,
        'deploy_commands' => "drush deploy -y\n",
        'build_steps' => "npm ci\nnpm run css\n",
    ])->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $env->slug]))
        ->assertSessionHas('success');

    expect($env->fresh()->deploy_commands)->toBe('drush deploy -y')
        ->and($site->fresh()->ownBuildStepsFor('production'))->toBe("npm ci\nnpm run css");
});

test('saving build steps stores one script per environment type and records the change', function (): void {
    [$user, $site] = buildStepsSite();

    saveBuildSteps($user, $site, [
        'production' => "# Theme assets\r\ncd web/themes/custom/settle && npm ci  \r\nnpm run css\r\n",
        'development' => '',
        'preview' => 'npm run css',
    ])->assertRedirect(route('sites.settings', $site->slug) . '#build-commands')->assertSessionHas('success');

    $site->refresh();
    $action = Action::query()->where('site_id', $site->id)->where('type', 'commands_change')->sole();

    expect($site->build_steps)->toBe([
        'production' => "# Theme assets\ncd web/themes/custom/settle && npm ci\nnpm run css",
        'preview' => 'npm run css',
        'inherit' => ['development', 'preview'],
    ])
        ->and($site->ownBuildStepsFor('development'))->toBe('')
        ->and($action->user_id)->toBe($user->id)
        ->and($action->environment_id)->toBeNull()
        ->and($action->status)->toBe('success')
        ->and($action->metadata['changed'])->toBe(['production', 'preview'])
        ->and($action->log)->toContain('+ npm run css');
});

test('emptying every editor clears the build steps', function (): void {
    [$user, $site] = buildStepsSite();
    $site->update(['build_steps' => ['production' => 'npm run css']]);

    saveBuildSteps($user, $site, ['production' => '', 'development' => '', 'preview' => ''])->assertSessionHas('success');

    expect($site->fresh()->build_steps)->toBe(['inherit' => []]);
});

test('saving unchanged build steps records nothing', function (): void {
    [$user, $site] = buildStepsSite();
    $site->update(['build_steps' => ['production' => 'npm run css']]);

    saveBuildSteps($user, $site, ['production' => "npm run css\n", 'development' => '', 'preview' => ''])
        ->assertSessionHas('success', 'Nothing changed.');

    expect(Action::query()->where('type', 'commands_change')->count())->toBe(0);
});

test('build steps must be printable text and a reasonable length', function (): void {
    [$user, $site] = buildStepsSite();

    saveBuildSteps($user, $site, [
        'production' => "npm run css\x1b[2J",
        'development' => '',
        'preview' => implode("\n", array_fill(0, 51, 'true')),
    ])->assertSessionHasErrors(['build_steps.production', 'build_steps.preview']);

    expect($site->fresh()->build_steps)->toBeNull();
});

test('people who cannot manage the site cannot change its build steps', function (): void {
    [, $site] = buildStepsSite();
    $stranger = User::factory()->create(['account_type' => 'customer']);

    $response = saveBuildSteps($stranger, $site, ['production' => 'id', 'development' => '', 'preview' => '']);

    expect($response->status())->toBeIn([403, 404])
        ->and($site->fresh()->build_steps)->toBeNull();
});

test('build settings list build commands, then site-wide steps, then deploy commands', function (): void {
    [$user, $site, $env] = buildStepsSite();
    $site->update(['build_steps' => ['production' => "# Theme\nnpm ci\nnpm run css", 'preview' => 'npm run preview']]);

    $this->actingAs($user)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $env->slug]))
        ->assertOk()
        ->assertSeeTextInOrder(['Build commands', 'Site-wide build steps', 'npm run css', 'Deploy commands'])
        ->assertDontSee('npm run preview');
});

test('the migration turns old build step rows into one script per environment type', function (): void {
    [, $site] = buildStepsSite();
    $other = Site::factory()->create();
    $row = fn (array $values): int => DB::table('build_commands')->insertGetId([...$values, 'created_at' => now(), 'updated_at' => now()]);
    $row(['site_id' => $site->id, 'name' => 'Lint', 'command' => 'npm run lint', 'order' => 30, 'enabled' => false, 'environments' => json_encode(['development'])]);
    $row(['site_id' => $site->id, 'name' => 'Theme assets', 'command' => 'cd web/themes/custom/settle && npm run css', 'order' => 10, 'enabled' => true, 'environments' => json_encode(['production', 'preview'])]);
    $row(['site_id' => $site->id, 'name' => 'Everywhere', 'command' => 'npm run icons', 'order' => 20, 'enabled' => true, 'environments' => null]);
    $row(['site_id' => $site->id, 'name' => 'Legacy', 'command' => 'make legacy', 'order' => 40, 'enabled' => true, 'environments' => json_encode(['main'])]);

    $migration = require database_path('migrations/2026_12_17_140100_copy_build_commands_into_site_build_steps.php');
    $migration->up();

    expect($site->fresh()->build_steps)->toBe([
        'production' => "# Theme assets\ncd web/themes/custom/settle && npm run css\n\n# Everywhere\nnpm run icons\n\n# Legacy (disabled)\n# make legacy",
        'development' => "# Everywhere\nnpm run icons\n\n# Lint (disabled)\n# npm run lint",
        'preview' => "# Theme assets\ncd web/themes/custom/settle && npm run css\n\n# Everywhere\nnpm run icons",
    ])
        ->and($other->fresh()->build_steps)->toBeNull()
        ->and(DB::table('build_commands')->where('site_id', $site->id)->count())->toBe(4);

    $migration->down();

    expect($site->fresh()->build_steps)->toBeNull();
});

test('development and preview follow Production until they are given their own steps', function (): void {
    [$user, $site] = buildStepsSite();

    expect($site->inheritsProductionBuildSteps('development'))->toBeTrue()
        ->and($site->inheritsProductionBuildSteps('preview'))->toBeTrue()
        ->and($site->inheritsProductionBuildSteps('production'))->toBeFalse();

    $test = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop', 'source_environment_id' => $site->environments()->first()->id]);

    $html = (string) $this->actingAs($user)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'build', 'env' => $test->slug]))
        ->assertOk()
        ->assertSee('name="build_steps_inherit"', false)
        ->getContent();

    expect($html)->toMatch('/<input[^>]*name="build_steps_inherit"[^>]*value="1"[^>]*checked/s');

    $this->actingAs($user)->put(route('sites.build-steps.update', $site->slug), [
        'build_steps' => ['production' => 'npm run css', 'development' => 'npm run dev', 'preview' => 'npm run preview'],
        'build_steps_inherit' => ['development' => '1', 'preview' => '0'],
    ])->assertSessionHas('success');

    $site->refresh();
    $action = Action::query()->where('site_id', $site->id)->where('type', 'commands_change')->sole();

    expect($site->buildStepsFor('development'))->toBe('npm run css')
        ->and($site->ownBuildStepsFor('development'))->toBe('npm run dev')
        ->and($site->buildStepsFor('preview'))->toBe('npm run preview')
        ->and($site->build_steps['inherit'])->toBe(['development'])
        ->and($action->log)->toContain('Preview environments now use their own build steps.');

    $this->actingAs($user)->put(route('sites.build-steps.update', $site->slug), [
        'build_steps' => ['production' => 'npm run css', 'development' => 'npm run dev', 'preview' => 'npm run preview'],
        'build_steps_inherit' => ['development' => '0', 'preview' => '0'],
    ]);

    expect($site->fresh()->buildStepsFor('development'))->toBe('npm run dev');
});

test('sites with migrated or saved steps keep their own scripts per type', function (): void {
    [, $site] = buildStepsSite();
    $site->update(['build_steps' => ['production' => 'npm run css']]);

    expect($site->inheritsProductionBuildSteps('development'))->toBeFalse()
        ->and($site->buildStepsFor('development'))->toBe('');
});

test('an inheriting environment runs the Production steps on deploy', function (): void {
    [, $site] = buildStepsSite();
    $site->update(['build_steps' => ['production' => 'npm run css', 'inherit' => ['preview']]]);
    $preview = Environment::factory()->for($site)->create(['type' => 'preview', 'slug' => 'feature-x', 'status' => 'active']);
    $provisioner = new class extends App\Services\MockSiteProvisioningService
    {
        public array $commands = [];

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->commands[] = $command;

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(App\Services\SiteProvisioningService::class, $provisioner);

    $result = app(App\Services\BuildCommandRunner::class)->runForEnvironment($preview, fn (): null => null);

    expect($result['success'])->toBeTrue()
        ->and($provisioner->commands)->toBe(['npm run css']);
});
