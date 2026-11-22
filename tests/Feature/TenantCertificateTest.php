<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Services\TenantCertificateService;
use App\Services\TraefikRouter;
use Illuminate\Support\Facades\Http;

test('tenant certificate service warms generated and verified custom hosts', function (): void {
    Http::fake([
        'https://cert-site.lifna.io/*' => Http::response('ok'),
        'https://www.cert-site.test/*' => Http::response('ok'),
        '*' => Http::response('missing', 404),
    ]);

    $site = Site::factory()->create([
        'slug' => 'cert-site',
        'custom_domain' => 'www.cert-site.test',
        'custom_domain_verified' => true,
        'ssl_status' => 'pending',
    ]);

    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://cert-site.lifna.io',
        'server_path' => 'cert-site-main-data',
        'status' => 'active',
    ]);

    $service = new TenantCertificateService(new TraefikRouter(tempnam(sys_get_temp_dir(), 'lifna-traefik-')));
    $results = $service->ensureAll();

    expect($results)
        ->toHaveKey('cert-site.lifna.io', true)
        ->toHaveKey('www.cert-site.test', true);

    expect($site->fresh()->ssl_status)->toBe('active');
    expect($env->fresh()->ssl_status)->toBe('active');
    expect(Action::where('type', 'ssl')->where('site_id', $site->id)->where('status', 'success')->exists())->toBeTrue();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://cert-site.lifna.io/');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://www.cert-site.test/');
});

test('tenant certificate service ignores local http environments', function (): void {
    Http::fake();

    $site = Site::factory()->create(['slug' => 'local-cert']);

    Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'type' => 'production',
        'url' => 'http://local-cert.lifna.test:8080',
        'server_path' => 'local-cert-main-data',
        'status' => 'active',
    ]);

    $service = new TenantCertificateService(new TraefikRouter(tempnam(sys_get_temp_dir(), 'lifna-traefik-')));

    expect($service->ensureAll())->toBe([]);

    Http::assertNothingSent();
});
