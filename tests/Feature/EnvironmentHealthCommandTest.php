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
        ->toContain("Schedule::command('lifna:check-environment-health')->everyFiveMinutes()->withoutOverlapping()");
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

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertSee('Finish the Drupal installer first.');

    $env->update(['drupal_installed_at' => now()]);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertDontSee('Finish the Drupal installer first.');
});
