<?php

use App\Models\Environment;
use App\Models\Site;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;

test('repair tenant runtime command repairs active environments', function (): void {
    $site = Site::factory()->create(['slug' => 'settlerailway', 'status' => 'active']);
    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'status' => 'active',
    ]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'dev',
        'status' => 'paused',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $repairs = [];

        public function repairRuntimeConfig(Environment $env): array
        {
            $this->repairs[] = "{$env->site->slug}/{$env->slug}";

            return [
                'success' => true,
                'output' => "repaired\n",
                'exit_code' => 0,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:repair-tenant-runtime')
        ->expectsOutput("Repairing {$site->slug}/{$env->slug}...")
        ->expectsOutput('  repaired')
        ->expectsOutput('Checked 1 environment(s); 0 failed.')
        ->assertExitCode(0);

    expect($provisioner->repairs)->toBe(['settlerailway/main']);
});

test('repair tenant runtime command can target one environment', function (): void {
    $site = Site::factory()->create(['slug' => 'settlerailway', 'status' => 'active']);
    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'status' => 'active',
    ]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'dev',
        'status' => 'active',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $repairs = [];

        public function repairRuntimeConfig(Environment $env): array
        {
            $this->repairs[] = "{$env->site->slug}/{$env->slug}";

            return [
                'success' => true,
                'output' => "repaired\n",
                'exit_code' => 0,
            ];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:repair-tenant-runtime', ['--site' => $site->slug, '--env' => $dev->slug])
        ->expectsOutput("Repairing {$site->slug}/{$dev->slug}...")
        ->expectsOutput('Checked 1 environment(s); 0 failed.')
        ->assertExitCode(0);

    expect($provisioner->repairs)->toBe(['settlerailway/dev']);
});
