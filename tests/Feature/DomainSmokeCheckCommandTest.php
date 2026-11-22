<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use Illuminate\Support\Facades\Http;

test('domain smoke check fails on a live domain self redirect', function (): void {
    $site = Site::factory()->create(['slug' => 'loop-site']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'loop-site-main-data',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake([
        'https://example.com/' => Http::response('', 301, [
            'Location' => 'https://example.com/',
        ]),
    ]);

    $this->artisan('lifna:smoke-check-domains', ['--site' => 'loop-site'])
        ->expectsOutputToContain('Self-redirect detected')
        ->expectsOutput('Checked 1 live domain(s); 1 failed.')
        ->assertFailed();
});

test('domain smoke check follows healthy canonical redirects', function (): void {
    $site = Site::factory()->create(['slug' => 'healthy-site']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'healthy-site-main-data',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake([
        'https://www.example.com/' => Http::response('', 301, [
            'Location' => 'https://example.com/',
        ]),
        'https://example.com/' => Http::response('', 200),
        'https://www.example.com/user' => Http::response('', 301, [
            'Location' => 'https://example.com/user/login',
        ]),
        'https://example.com/user/login' => Http::response('', 200),
    ]);

    $this->artisan('lifna:smoke-check-domains', ['--site' => 'healthy-site'])
        ->expectsOutputToContain('ok: healthy-site: www.example.com -> https://example.com/user/login (200)')
        ->expectsOutput('Checked 1 live domain(s); all healthy.')
        ->assertSuccessful();
});

test('domain smoke check fails when login redirects to http', function (): void {
    $site = Site::factory()->create(['slug' => 'login-site']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'login-site-main-data',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake([
        'https://example.com/' => Http::response('', 200),
        'https://example.com/user' => Http::response('', 302, [
            'Location' => 'http://example.com/user/login',
        ]),
    ]);

    $this->artisan('lifna:smoke-check-domains', ['--site' => 'login-site'])
        ->expectsOutputToContain('HTTPS URL redirected to insecure URL http://example.com/user/login.')
        ->expectsOutput('Checked 1 live domain(s); 1 failed.')
        ->assertFailed();
});

test('domain smoke check is scheduled', function (): void {
    $schedule = file_get_contents(base_path('routes/console.php'));

    expect($schedule)
        ->toContain("Schedule::command('lifna:smoke-check-domains')->everyThirtyMinutes()->withoutOverlapping()");
});

test('production deploy smoke checks live domains after domain sync', function (): void {
    $workflow = file_get_contents(base_path('.github/workflows/deploy-production.yml'));

    expect($workflow)
        ->toContain('php artisan lifna:verify-domains')
        ->toContain('php artisan lifna:smoke-check-domains')
        ->and(strpos($workflow, 'php artisan lifna:verify-domains'))
        ->toBeLessThan(strpos($workflow, 'php artisan lifna:smoke-check-domains'));
});
