<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\DomainVerifier;
use App\Services\SiteSettingsGenerator;
use App\Services\TenantCertificateService;
use App\Services\TraefikRouter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

test('owner can add more than one production custom domain', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);

    $site = Site::factory()->for($user)->create([
        'billing_status' => 'exempt',
        'custom_domain' => null,
    ]);

    $this->actingAs($user)
        ->post(route('sites.domain', $site->slug), ['custom_domain' => 'www.example.com'])
        ->assertSessionHasNoErrors();

    $this->actingAs($user)
        ->post(route('sites.domain', $site->slug), ['custom_domain' => 'example.com'])
        ->assertSessionHasNoErrors();

    $site->refresh();

    expect($site->domains()->pluck('domain')->all())->toBe(['www.example.com', 'example.com'])
        ->and($site->domains()->where('is_primary', true)->value('domain'))->toBe('www.example.com')
        ->and($site->custom_domain)->toBe('www.example.com');
});

test('verified domain can be made the default production domain', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'default-site']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://default-site.lifna.io',
        'server_path' => 'default-site-main-data',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'active',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'active',
    ]);

    $this->actingAs($user)
        ->post(route('sites.domains.primary', [$site->slug, $domain->id]))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $site->refresh();

    expect($site->domains()->where('is_primary', true)->value('domain'))->toBe('example.com')
        ->and($site->custom_domain)->toBe('example.com')
        ->and($site->main_url)->toBe('https://example.com');
});

test('traefik redirects verified secondary production domains to the default', function (): void {
    $site = Site::factory()->create(['slug' => 'redirect-site']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://redirect-site.lifna.io',
        'server_path' => 'redirect-site-main-data',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');

    (new TraefikRouter($path))->regenerate();

    $yaml = file_get_contents($path);

    expect($yaml)
        ->toContain('Host(`www.example.com`)')
        ->toContain('Host(`example.com`)')
        ->toContain('redirectRegex')
        ->toContain('https://www.example.com/${1}');
});

test('traefik ignores an unverified primary domain when routing live domains', function (): void {
    $site = Site::factory()->create(['slug' => 'pending-default']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://pending-default.lifna.io',
        'server_path' => 'pending-default-main-data',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => false,
        'domain_status' => 'pending',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');

    (new TraefikRouter($path))->regenerate();

    $yaml = file_get_contents($path);

    expect($yaml)
        ->toContain('Host(`example.com`)')
        ->not->toContain('Host(`www.example.com`)')
        ->not->toContain('https://www.example.com/${1}');
});

test('adding a verified live domain redirects the production platform domain to the default', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'slug' => 'canonical',
        'billing_status' => 'exempt',
        'custom_domain' => null,
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://canonical.lifna.site',
        'server_path' => 'canonical-main-data',
    ]);

    app()->instance(DomainVerifier::class, new class extends DomainVerifier
    {
        public function verifySiteDomain(SiteDomain $domain): array
        {
            $domain->update([
                'domain_status' => 'verified',
                'verified' => true,
                'last_checked_at' => now(),
                'check_error' => null,
                'ssl_status' => 'pending',
            ]);

            if ($domain->is_primary) {
                $domain->site?->update([
                    'custom_domain_verified' => true,
                    'domain_status' => 'verified',
                    'ssl_status' => 'pending',
                ]);
            }

            return ['status' => 'verified', 'message' => 'Verified.'];
        }
    });

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');
    app()->instance(TraefikRouter::class, new TraefikRouter($path));

    $this->actingAs($user)
        ->post(route('sites.domain', $site->slug), ['custom_domain' => 'www.example.com'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $config = Yaml::parseFile($path);
    $router = $config['http']['routers']['lifna-canonical-main'];
    $middleware = $config['http']['middlewares']['lifna-canonical-main-platform-redirect']['redirectRegex'];

    expect($router['rule'])->toBe('Host(`canonical.lifna.site`)')
        ->and($router['middlewares'])->toBe(['lifna-canonical-main-platform-redirect'])
        ->and($middleware['regex'])->toBe('^https?://canonical\\.lifna\\.site/?(.*)')
        ->and($middleware['replacement'])->toBe('https://www.example.com/${1}')
        ->and($middleware['permanent'])->toBeTrue();
});

test('certificate service warms all verified production custom domains', function (): void {
    Http::fake([
        'https://certs.lifna.io/*' => Http::response('ok'),
        'https://www.example.com/*' => Http::response('ok'),
        'https://example.com/*' => Http::response('ok'),
        '*' => Http::response('missing', 404),
    ]);

    $site = Site::factory()->create(['slug' => 'certs']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'url' => 'https://certs.lifna.io',
        'server_path' => 'certs-main-data',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $service = new TenantCertificateService(new TraefikRouter(tempnam(sys_get_temp_dir(), 'lifna-traefik-')));
    $results = $service->ensureAll();

    expect($results)
        ->toHaveKey('www.example.com', true)
        ->toHaveKey('example.com', true);

    Http::assertSent(fn ($request): bool => $request->url() === 'https://www.example.com/');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://example.com/');
});

test('site settings trust all verified production custom domains', function (): void {
    $site = Site::factory()->create(['slug' => 'trusted']);
    $env = Environment::factory()->for($site)->create([
        'url' => 'https://trusted.lifna.site',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $env->setRelation('site', $site->fresh(['domains']));
    $settings = app(SiteSettingsGenerator::class)->generate($env);

    expect($settings)
        ->toContain('^www\\\\.example\\\\.com$')
        ->toContain('^example\\\\.com$');
});

test('site settings redirect verified secondary domains to the default domain', function (): void {
    $site = Site::factory()->create(['slug' => 'canonical']);
    $env = Environment::factory()->for($site)->create([
        'url' => 'https://canonical.lifna.site',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'edenarchitecture.co.uk',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.edenarchitecture.co.uk',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $env->setRelation('site', $site->fresh(['domains']));
    $settings = app(SiteSettingsGenerator::class)->generate($env);

    expect($settings)
        ->toContain('$lifnaCanonicalHost = \'edenarchitecture.co.uk\';')
        ->toContain('\'canonical.lifna.site\' => true')
        ->toContain('\'www.edenarchitecture.co.uk\' => true')
        ->toContain('HTTP_X_FORWARDED_HOST')
        ->toContain('HTTP_X_LIFNA_HOST')
        ->toContain("PHP_SAPI !== 'cli'")
        ->toContain('Location: https://');
});

test('site settings do not redirect or exit during cli bootstrap', function (): void {
    $site = Site::factory()->create(['slug' => 'canonical-cli']);
    $env = Environment::factory()->for($site)->create([
        'url' => 'https://canonical-cli.lifna.site',
    ]);

    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    $env->setRelation('site', $site->fresh(['domains']));
    $settings = app(SiteSettingsGenerator::class)->generate($env);
    $settings = (string) preg_replace(
        '/^<\?php\n/',
        "<?php\n\$_SERVER['HTTP_HOST'] = 'canonical-cli.lifna.site';\n\$_SERVER['REQUEST_URI'] = '/cron';\n",
        $settings,
        1,
    );
    $path = tempnam(sys_get_temp_dir(), 'lifna-cli-settings-');

    try {
        file_put_contents($path, $settings . "\necho 'cli-bootstrap-continued';\n");
        $process = new Process([PHP_BINARY, $path]);
        $process->run();

        expect($process->isSuccessful())->toBeTrue()
            ->and($process->getOutput())->toContain('cli-bootstrap-continued');
    } finally {
        @unlink($path);
    }
});

test('bunny apex domains verify when dns is flattened to bunny edge addresses', function (): void {
    $site = Site::factory()->create([
        'slug' => 'bunny-site',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => '12345',
        'bunny_cdn_hostname' => 'lifna-bunny-site.b-cdn.net',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'is_primary' => true,
        'verified' => false,
        'domain_status' => 'pending',
    ]);

    $verifier = new class extends DomainVerifier
    {
        protected function dnsRecords(string $domain, int $type): array
        {
            if ($domain !== 'example.com') {
                return [];
            }

            return match ($type) {
                DNS_A => [['ip' => '143.244.38.134']],
                DNS_AAAA => [['ipv6' => '2400:52e0:1e03::1312:1']],
                default => [],
            };
        }

        protected function reverseDns(string $ip): ?string
        {
            return match ($ip) {
                '143.244.38.134' => '143-244-38-134.bunnyinfra.net',
                '2400:52e0:1e03::1312:1' => '2400-52e0-1e03--1312-1.bunnyinfra.net',
                default => null,
            };
        }
    };

    $result = $verifier->verifySiteDomain($domain);

    expect($result['status'])->toBe('verified')
        ->and($domain->fresh()->verified)->toBeTrue()
        ->and($site->fresh()->custom_domain_verified)->toBeTrue();
});

test('bunny activation marks the matching site domain ssl active', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-bunny-site.b-cdn.net',
        'ssl_status' => 'pending',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'pending',
    ]);

    Http::fake([
        'https://api.bunny.net/pullzone/12345/addHostname' => Http::response([], 204),
        'https://api.bunny.net/pullzone/loadFreeCertificate*' => Http::response([], 200),
        'https://api.bunny.net/pullzone/12345/setForceSSL' => Http::response([], 204),
    ]);

    app(App\Services\BunnyCdnService::class)->activateCustomHostnameFor($site, 'example.com');

    expect($site->fresh()->ssl_status)->toBe('active')
        ->and($domain->fresh()->ssl_status)->toBe('active')
        ->and(Action::where('type', 'ssl')->where('site_id', $site->id)->where('status', 'success')->exists())->toBeTrue();
});

test('bunny canonical redirects send secondary domains to the default domain', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-eden.b-cdn.net',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'edenarchitecture.co.uk',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.edenarchitecture.co.uk',
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake(function ($request) {
        if ($request->method() === 'GET' && $request->url() === 'https://api.bunny.net/pullzone/12345') {
            return Http::response([
                'DisableCookies' => false,
                'OriginHostHeader' => 'edenarchitecture.lifna.site',
                'EdgeRules' => [
                    [
                        'Guid' => 'stale-rule',
                        'Description' => 'Lifna canonical redirect: edenarchitecture.co.uk -> www.edenarchitecture.co.uk',
                    ],
                ],
            ]);
        }

        if ($request->method() === 'POST' && $request->url() === 'https://api.bunny.net/pullzone/12345') {
            return Http::response([], 204);
        }

        if ($request->method() === 'DELETE' && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/stale-rule') {
            return Http::response([], 204);
        }

        if ($request->method() === 'POST' && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate') {
            return Http::response([], 201);
        }

        if ($request->method() === 'POST' && $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache') {
            return Http::response([], 204);
        }

        return Http::response([], 404);
    });

    app(App\Services\BunnyCdnService::class)->syncCanonicalRedirects($site);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request['OriginHostHeader'] === 'edenarchitecture.co.uk');
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/stale-rule');
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/edgerules/addOrUpdate'
        && ! array_key_exists('Guid', $request->data())
        && $request['ActionType'] === 1
        && $request['ActionParameter1'] === 'https://edenarchitecture.co.uk{{path}}'
        && $request['ActionParameter2'] === '301'
        && $request['Triggers'][0]['Type'] === 0
        && $request['Triggers'][0]['PatternMatches'] === ['*://www.edenarchitecture.co.uk/*']);
    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
});

test('bunny canonical sync keeps a pod site\'s origin host on the environment hostname', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'slug' => 'acme',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-acme.b-cdn.net',
    ]);
    Environment::factory()->for($site)->create([
        'type' => 'production',
        'url' => 'https://acme.lifna.site',
        'server_id' => Server::factory()->create()->id,
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'acme.example',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake(fn ($request) => $request->method() === 'GET'
        ? Http::response(['DisableCookies' => false, 'OriginHostHeader' => 'acme.example', 'EdgeRules' => []])
        : Http::response([], 204));

    app(App\Services\BunnyCdnService::class)->syncCanonicalRedirects($site->fresh());

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345'
        && $request['OriginHostHeader'] === 'acme.lifna.site');
});

test('bunny canonical sync leaves origin host alone when already canonical', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-eden.b-cdn.net',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'edenarchitecture.co.uk',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
    ]);

    Http::fake([
        'https://api.bunny.net/pullzone/12345' => Http::response([
            'DisableCookies' => false,
            'OriginHostHeader' => 'edenarchitecture.co.uk',
            'EdgeRules' => [],
        ]),
    ]);

    app(App\Services\BunnyCdnService::class)->syncCanonicalRedirects($site);

    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345');
    Http::assertNotSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.bunny.net/pullzone/12345/purgeCache');
});

test('domain verification preserves active ssl status', function (): void {
    config(['lifna.bunny.enabled' => true]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-bunny-site.b-cdn.net',
        'ssl_status' => 'active',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'is_primary' => true,
        'verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'active',
    ]);

    $verifier = new class extends DomainVerifier
    {
        protected function dnsRecords(string $domain, int $type): array
        {
            if ($domain === 'example.com' && $type === DNS_CNAME) {
                return [['target' => 'lifna-bunny-site.b-cdn.net']];
            }

            return [];
        }
    };

    $verifier->verifySiteDomain($domain);

    expect($domain->fresh()->ssl_status)->toBe('active')
        ->and($site->fresh()->ssl_status)->toBe('active');
});

test('scheduled domain verification retries bunny activation for verified pending domains', function (): void {
    config([
        'lifna.bunny.enabled' => true,
        'lifna.bunny.api_key' => 'test-bunny-key',
        'lifna.bunny.base_url' => 'https://api.bunny.net',
    ]);

    $site = Site::factory()->create([
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 12345,
        'bunny_cdn_hostname' => 'lifna-bunny-site.b-cdn.net',
        'ssl_status' => 'pending',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'example.com',
        'verified' => true,
        'domain_status' => 'verified',
        'ssl_status' => 'pending',
    ]);

    Http::fake([
        'https://api.bunny.net/pullzone/12345/addHostname' => Http::response([], 204),
        'https://api.bunny.net/pullzone/loadFreeCertificate*' => Http::response([], 200),
        'https://api.bunny.net/pullzone/12345/setForceSSL' => Http::response([], 204),
    ]);

    Artisan::call('lifna:verify-domains');

    expect($domain->fresh()->ssl_status)->toBe('active')
        ->and($site->fresh()->ssl_status)->toBe('active');
});

test('domains page says when a connected domain still has no live site behind it', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'exempt', 'status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => null, 'last_health_check_at' => null]);
    SiteDomain::create(['site_id' => $site->id, 'domain' => 'www.example.com', 'is_primary' => true, 'verified' => true, 'domain_status' => 'verified', 'ssl_status' => 'active']);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('data-domains-reachability', false)
        ->assertSee('Production is not live yet');
});

test('domains page separates connected dns from a site that is not responding', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'exempt', 'status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now(), 'last_health_check_at' => now(), 'health_ok' => false, 'health_message' => 'HTTP 502 from the site.']);
    SiteDomain::create(['site_id' => $site->id, 'domain' => 'www.example.com', 'is_primary' => true, 'verified' => true, 'domain_status' => 'verified', 'ssl_status' => 'active']);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('Production is not responding')
        ->assertSee('HTTP 502 from the site.')
        ->assertSee('Connected');
});

test('domains page adds no note when production answers its health checks', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'exempt', 'status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now(), 'last_health_check_at' => now(), 'health_ok' => true]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertDontSee('data-domains-reachability', false);
});
