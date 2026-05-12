<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('customer can create new Drupal CMS site', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'My Drupal Site',
        'slug' => 'my-drupal-site',
        'type' => 'new',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'my-drupal-site')->first();
    expect($site)->not->toBeNull();
    expect($site->type)->toBe('new');
    expect($site->status)->toBe('provisioning');
    expect($site->billing_status)->toBe('free');

    Queue::assertPushed(ProvisionSiteJob::class);
});

test('customer can import GitHub project', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Imported Site',
        'slug' => 'imported-site',
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/drupal-site.git',
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'imported-site')->first();
    expect($site->type)->toBe('github');
    expect($site->git_remote_url)->toBe('https://github.com/example/drupal-site.git');
    expect($site->git_provider)->toBe('github');
});

test('free site has no billing at creation', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Free Site',
        'slug' => 'free-site',
        'type' => 'new',
    ]);

    $site = Site::where('slug', 'free-site')->first();
    expect($site->billing_status)->toBe('free');
    expect($site->stripe_subscription_id)->toBeNull();
});

test('real provisioner leaves new Drupal sites for browser installer', function () {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($source)
        ->toContain("'LIFNA_AUTO_INSTALL=0'")
        ->not->toContain("'LIFNA_AUTO_INSTALL=1'");
});

test('runner heal disables Drupal asset aggregation for predictable CSS serving', function () {
    $source = file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh'));

    expect($source)
        ->toContain('system.performance')
        ->toContain(".preprocess', false")
        ->toContain('Disabled CSS/JS aggregation');
});

test('runner redirects pending installs to Drupal installer', function () {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $heal = file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh'));

    expect($entrypoint)
        ->toContain('.lifna-install-pending')
        ->toContain('LIFNA_INSTALLER_REDIRECT')
        ->toContain('/core/install.php')
        ->toContain('while true')
        ->toContain('keep clearing install marker');

    expect($heal)
        ->toContain('placeholder-for-uid-1')
        ->toContain('removed installer redirect marker');
});

test('real provisioner removes stale volumes before first scaffold', function () {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($source)
        ->toContain('blank($env->server_path)')
        ->toContain("'volume', 'rm', '-f', \$volume")
        ->toContain('old Docker volume');
});

test('customer can retry failed site provisioning', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'name' => 'Retry Me',
        'slug' => 'retry-me',
        'status' => 'failed',
    ]);
    $env = Environment::factory()->for($site)->create([
        'status' => 'failed',
        'server_path' => null,
        'health_message' => 'Previous provisioning failed.',
    ]);
    $failedAction = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'failed',
        'message' => 'Provisioning failed.',
        'started_at' => now()->subMinute(),
        'finished_at' => now(),
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedAction->id]));

    $response->assertRedirect();
    expect($site->fresh()->status)->toBe('provisioning');
    expect($env->fresh()->status)->toBe('provisioning');
    expect(Action::where('site_id', $site->id)->where('type', 'provision')->where('status', 'pending')->exists())->toBeTrue();
    Queue::assertPushed(ProvisionSiteJob::class);
});

test('site provisioning retry is blocked while another action is active', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create(['status' => 'failed']);
    $failedAction = Action::create([
        'site_id' => $site->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'failed',
        'message' => 'Provisioning failed.',
    ]);
    Action::create([
        'site_id' => $site->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'running',
        'message' => 'Deploying.',
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedAction->id]));

    $response->assertSessionHas('error', 'A provisioning or deployment action is already in progress.');
    expect($site->fresh()->status)->toBe('failed');
    Queue::assertNotPushed(ProvisionSiteJob::class);
});

test('retrying a failed deploy without a provisioned container requeues provisioning', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'name' => 'Missing Container',
        'slug' => 'missing-container',
        'status' => 'failed',
    ]);
    $env = Environment::factory()->for($site)->create([
        'status' => 'failed',
        'server_path' => null,
        'branch' => 'main',
    ]);
    $failedDeploy = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'composer install failed',
        'metadata' => ['branch' => 'main'],
    ]);

    $response = $this->actingAs($user)->post(route('actions.retry', [$site->slug, $failedDeploy->id]));

    $response->assertRedirect();
    expect($site->fresh()->status)->toBe('provisioning');
    expect($env->fresh()->status)->toBe('provisioning');
    expect(Action::where('site_id', $site->id)->where('type', 'provision')->where('status', 'pending')->exists())->toBeTrue();
    Queue::assertPushed(ProvisionSiteJob::class);
});
