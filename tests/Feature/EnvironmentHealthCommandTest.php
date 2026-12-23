<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;

test('environment health command refreshes stale installed site status', function (): void {
    $site = Site::factory()->create(['slug' => 'settlerailway']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'status' => 'active',
        'server_path' => '/srv/lifna/settlerailway/main',
        'health_ok' => true,
        'health_message' => 'Web server responding (HTTP 302). Drupal not yet installed.',
        'last_health_check_at' => now()->subDay(),
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runHealthCheck(Environment $env): array
        {
            return [
                'success' => true,
                'http_status' => 200,
                'drush_status' => true,
                'message' => 'Health checks passed (HTTP 200, Drupal bootstrap ok).',
            ];
        }
    });

    $this->artisan('lifna:check-environment-health', ['--site' => 'settlerailway'])
        ->expectsOutputToContain('settlerailway/main: Health checks passed')
        ->expectsOutput('Checked 1 environment(s).')
        ->assertSuccessful();

    expect($env->fresh())
        ->health_ok->toBeTrue()
        ->health_message->toBe('Health checks passed (HTTP 200, Drupal bootstrap ok).')
        ->last_health_check_at->not->toBeNull()
        ->drupal_installed_at->not->toBeNull();
});

test('environment health command is scheduled', function (): void {
    $schedule = file_get_contents(base_path('routes/console.php'));

    expect($schedule)
        ->toContain("Schedule::command('lifna:check-environment-health')->everyFiveMinutes()->withoutOverlapping(");
});

test('environment health command also checks environments on pods and keeps the installed mark through an outage', function (): void {
    $pod = App\Models\Server::factory()->create();
    $site = Site::factory()->create(['slug' => 'podsite']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'status' => 'active',
        'server_id' => $pod->id,
        'server_path' => null,
        'drupal_installed_at' => now()->subDay(),
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runHealthCheck(Environment $env): array
        {
            return ['success' => false, 'http_status' => 502, 'drush_status' => false, 'message' => 'Health check failed (HTTP 502).'];
        }
    });

    $this->artisan('lifna:check-environment-health', ['--site' => 'podsite'])
        ->expectsOutput('Checked 1 environment(s).')
        ->assertSuccessful();

    expect($env->fresh())
        ->health_ok->toBeFalse()
        ->drupal_installed_at->not->toBeNull();
});

test('the site page stops asking to finish the installer once drupal is installed', function (): void {
    $user = App\Models\User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'active']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active']);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertSee('Finish the Drupal installer');

    $env->update(['drupal_installed_at' => now()]);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertDontSee('Finish the Drupal installer');
});

test('opening the site page checks a pod site that has no installed mark yet', function (): void {
    $user = App\Models\User::factory()->create();
    $pod = App\Models\Server::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'active']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'server_id' => $pod->id, 'server_path' => null]);

    Illuminate\Support\Facades\Queue::fake();
    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk();
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\RefreshDrupalInstallStateJob::class, fn ($job) => $job->environment->is($env));

    (new App\Jobs\RefreshDrupalInstallStateJob($env))->handle(app(App\Services\EnvironmentService::class));

    expect($env->fresh()->drupal_installed_at)->not->toBeNull();
});

test('opening the site page does not recheck a site already marked installed or checked recently', function (): void {
    $user = App\Models\User::factory()->create();
    $pod = App\Models\Server::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'active']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'server_id' => $pod->id, 'last_health_check_at' => now()->subMinute()]);

    Illuminate\Support\Facades\Queue::fake();
    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk();
    $env->update(['last_health_check_at' => null, 'drupal_installed_at' => now()]);
    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk();

    Illuminate\Support\Facades\Queue::assertNotPushed(App\Jobs\RefreshDrupalInstallStateJob::class);
});

test('the backfill marks environments with a deploy that ran drush as installed', function (): void {
    $site = Site::factory()->create();
    $installed = Environment::factory()->for($site)->create(['slug' => 'main']);
    $pending = Environment::factory()->for($site)->create(['slug' => 'develop']);
    App\Models\Deployment::create(['branch' => 'main', 'site_id' => $site->id, 'environment_id' => $installed->id, 'status' => 'success', 'finished_at' => now()->subDay(), 'steps' => [['step' => 'drush_updb', 'status' => 'ok']]]);
    App\Models\Deployment::create(['branch' => 'main', 'site_id' => $site->id, 'environment_id' => $pending->id, 'status' => 'success', 'steps' => [['step' => 'drupal_post_install', 'status' => 'skipped']]]);

    (require database_path('migrations/2026_12_17_140000_backfill_drupal_installed_at.php'))->up();

    expect($installed->fresh()->drupal_installed_at)->not->toBeNull()
        ->and($pending->fresh()->drupal_installed_at)->toBeNull();
});

test('one environment that cannot be checked does not stop the ones after it', function (): void {
    $site = Site::factory()->create();
    foreach (['unreachable', 'main'] as $slug) {
        Environment::factory()->for($site)->create(['slug' => $slug, 'status' => 'active', 'server_path' => 'volume', 'health_ok' => false, 'last_health_check_at' => null]);
    }
    $this->mock(SiteProvisioningService::class, fn ($mock) => $mock->shouldReceive('runHealthCheck')->andReturnUsing(
        fn (Environment $env): array => $env->slug === 'main' ? ['success' => true, 'message' => 'ok'] : throw new RuntimeException('Pod is offline'),
    ));

    $this->artisan('lifna:check-environment-health')->assertSuccessful();

    $checked = $site->environments()->pluck('last_health_check_at', 'slug');
    expect($checked['main'])->not->toBeNull()->and($checked['unreachable'])->toBeNull();
});
