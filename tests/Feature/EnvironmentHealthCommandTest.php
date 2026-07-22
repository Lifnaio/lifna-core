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
        ->last_health_check_at->not->toBeNull();
});

test('environment health command is scheduled', function (): void {
    $schedule = file_get_contents(base_path('routes/console.php'));

    expect($schedule)
        ->toContain("Schedule::command('lifna:check-environment-health')->everyFiveMinutes()->withoutOverlapping()");
});
