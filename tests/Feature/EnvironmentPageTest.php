<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

test('environment page groups controls and keeps active health copy calm', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
        'php_version' => '8.3',
    ]);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'status' => 'active',
        'server_path' => '/srv/lifna/jane/main',
        'health_message' => 'Health checks passed (HTTP 200, Drupal bootstrap ok).',
        'deploy_mode' => 'manual',
    ]);
    $env->env_vars = ['STRIPE_SECRET_KEY' => 'sk_test_value'];
    $env->save();

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'db_query',
        'status' => 'failed',
        'message' => 'A historical query failed.',
        'created_at' => now()->subMinutes(2),
        'updated_at' => now()->subMinutes(2),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('data-env-controls-nav', false)
        ->assertSee('aria-label="Environment controls"', false)
        ->assertSee('sticky top-3', false)
        ->assertSee('<details', false)
        ->assertSee('Quick links')
        ->assertSee('Drupal')
        ->assertSee('Data and access')
        ->assertSee('Clear cache')
        ->assertSee('Run cron')
        ->assertSee('DB console')
        ->assertSee('Shell')
        ->assertSee('Backups')
        ->assertSee('Export data')
        ->assertSee(route('exports.create', [$site->slug, 'environment' => $env->slug]), false)
        ->assertSee('Env vars')
        ->assertSee('Environment summary')
        ->assertSee('Deployment')
        ->assertSee('Health')
        ->assertSee('Last health check')
        ->assertSee('Recent activity')
        ->assertDontSee('Current issue')
        ->assertDontSee('Current error')
        ->assertDontSee('Activity filters')
        ->assertDontSee('Runtime')
        ->assertDontSee('Deploy mode')
        ->assertDontSee('Drupal maintenance')
        ->assertDontSee('MORE');
});

test('environment page can manage deploy build commands', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'status' => 'active',
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Build commands')
        ->assertSee('cd web/themes/custom/settle &amp;&amp; npm install &amp;&amp; npm run css', false);

    $this->actingAs($user)
        ->post(route('environments.build-commands.store', [$site->slug, $env->slug]), [
            'name' => 'Compile theme assets',
            'command' => 'cd web/themes/custom/settle && npm run css',
            'order' => 10,
            'enabled' => '1',
            'environments' => ['production'],
        ])
        ->assertRedirect()
        ->assertSessionHas('success');

    $command = $site->buildCommands()->first();

    expect($command)->not->toBeNull()
        ->and($command->name)->toBe('Compile theme assets')
        ->and($command->command)->toBe('cd web/themes/custom/settle && npm run css')
        ->and($command->enabled)->toBeTrue()
        ->and($command->environments)->toBe(['production']);
});

test('failed environment page surfaces the current issue', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'failed',
        'health_message' => 'Container failed health check.',
    ]);

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Deploy failed during health check.',
        'created_at' => now()->subMinutes(4),
        'updated_at' => now()->subMinutes(4),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Current issue')
        ->assertSee('Container failed health check.')
        ->assertSee('View error log')
        ->assertDontSee('Last health check');
});
