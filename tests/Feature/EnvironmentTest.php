<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\TraefikRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('main and develop branch mapping', function (): void {
    $site = Site::factory()->create([
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $service = app(EnvironmentService::class);
    $prod = $service->createProductionEnvironment($site);
    $dev = $service->createDevelopEnvironment($site);

    expect($prod->branch)->toBe('main');
    expect($prod->type)->toBe('production');
    expect($dev->branch)->toBe('develop');
    expect($dev->type)->toBe('development');
});

test('environments use the site PHP runtime version', function (): void {
    Queue::fake();

    $site = Site::factory()->create([
        'php_version' => '8.4',
    ]);
    $source = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'php_version' => '8.3',
    ]);

    $service = app(EnvironmentService::class);
    $preview = $service->createPreviewEnvironment($site, 'feature/site-runtime', $source->slug);

    expect($preview->php_version)->toBe('8.4');
});

test('site runtime changes require confirmation and apply to every environment', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'php_version' => '8.4',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'php_version' => '8.4',
        'server_path' => 'runtime-main-data',
    ]);
    $other = Environment::factory()->for($site)->create([
        'slug' => 'develop',
        'php_version' => '8.4',
        'server_path' => 'runtime-develop-data',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };

    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)->post(route('sites.runtime', $site->slug), [
        'php_version' => '8.5',
    ])->assertSessionHasErrors(['confirm_runtime_change', 'confirm_site_slug']);

    $this->actingAs($user)->post(route('sites.runtime', $site->slug), [
        'php_version' => '8.5',
        'confirm_runtime_change' => '1',
        'confirm_site_slug' => $site->slug,
    ])->assertRedirect();

    expect($site->fresh()->php_version)->toBe('8.5');
    expect($env->fresh()->php_version)->toBe('8.5');
    expect($other->fresh()->php_version)->toBe('8.5');
    expect($env->fresh()->status)->toBe('active');
    expect($env->fresh()->health_message)->toBeNull();
    expect(collect($provisioner->restarted)->sort()->values()->all())->toBe(['develop', 'main']);
});

test('site runtime restart records provisioner failure reason', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'php_version' => '8.4',
        'server_path' => 'runtime-main-data',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function createEnvironment(Site $site, Environment $env): bool
        {
            $env->update(['status' => 'failed', 'health_message' => 'runner image missing bcmath']);

            return false;
        }
    });

    $this->actingAs($user)->post(route('sites.runtime', $site->slug), [
        'php_version' => '8.5',
        'confirm_runtime_change' => '1',
        'confirm_site_slug' => $site->slug,
    ])->assertRedirect();

    $action = $site->actions()->where('type', 'restart')->where('environment_id', $env->id)->latest('id')->first();

    expect($action->status)->toBe('failed');
    expect($action->message)->toBe('runner image missing bcmath');
});

test('sites already on PHP 8.3 keep it but cannot switch back once upgraded', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create(['php_version' => '8.3']);
    $newer = Site::factory()->for($user)->create(['php_version' => '8.4']);

    expect($site->phpVersionChoices())->toBe(['8.3', '8.4', '8.5'])
        ->and($newer->phpVersionChoices())->toBe(['8.4', '8.5']);

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('value="8.3"', false)
        ->assertSee('not offered for new sites');

    $this->actingAs($user)->get(route('sites.settings', $newer->slug))
        ->assertOk()
        ->assertSee('value="8.5"', false)
        ->assertDontSee('value="8.3"', false);

    $this->actingAs($user)->post(route('sites.runtime', $site->slug), [
        'php_version' => '8.3',
        'confirm_runtime_change' => '1',
        'confirm_site_slug' => $site->slug,
    ])->assertSessionHasNoErrors();

    $this->actingAs($user)->post(route('sites.runtime', $newer->slug), [
        'php_version' => '8.3',
        'confirm_runtime_change' => '1',
        'confirm_site_slug' => $newer->slug,
    ])->assertSessionHasErrors(['php_version']);

    expect($site->fresh()->php_version)->toBe('8.3')
        ->and($newer->fresh()->php_version)->toBe('8.4');
});

test('site settings page exposes runtime email and access controls', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Site details')
        ->assertSee('Save site name')
        ->assertSee(route('sites.name.update', $site->slug), false)
        ->assertSee('Change runtime')
        ->assertSee('Database')
        ->assertSee('Add-ons')
        ->assertSee('Redis cache')
        ->assertSee('Outgoing email')
        ->assertSee('Lifna relay')
        ->assertSee('data-email-custom-details class="rounded-xl border border-slate-200 p-4 space-y-4 hidden"', false)
        ->assertSee('Hide this site from search engines')
        ->assertSee('Allowed viewer IPs')
        ->assertDontSee('Solr');
});

test('site settings can update the site display name', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'name' => 'Old project name',
        'slug' => 'old-project-name',
    ]);

    $this->actingAs($user)
        ->patch(route('sites.name.update', $site->slug), [
            'site_name' => 'New project name',
        ])
        ->assertRedirect();

    $site->refresh();
    expect($site->name)->toBe('New project name')
        ->and($site->slug)->toBe('old-project-name');

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('New project name settings');
});

test('site settings page shows custom smtp details when custom smtp is selected', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create(['email_use_platform_relay' => false]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('data-email-custom-details class="rounded-xl border border-slate-200 p-4 space-y-4 "', false)
        ->assertSee('Custom SMTP details');
});

test('site access settings normalize IP allowlist and restart provisioned environments', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create();
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'access-main-data',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'develop',
        'server_path' => 'access-develop-data',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };

    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)->post(route('sites.access.save', $site->slug), [
        'hide_from_search_engines' => '1',
        'access_allowed_ips' => "203.0.113.10\n198.51.100.0/24, 2001:db8::/32",
    ])->assertRedirect();

    $site->refresh();
    expect($site->hide_from_search_engines)->toBeTrue();
    expect($site->accessAllowedIps())->toBe(['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);
    expect(collect($provisioner->restarted)->sort()->values()->all())->toBe(['develop', 'main']);
});

test('site access settings reject invalid IP allowlist entries', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)->post(route('sites.access.save', $site->slug), [
        'access_allowed_ips' => "203.0.113.10\nnot-an-ip",
    ])->assertSessionHasErrors(['access_allowed_ips']);

    expect($site->fresh()->access_allowed_ips)->toBeNull();
});

test('site email settings can disable outgoing delivery', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create(['email_sending_enabled' => true]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'email-main-data',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };

    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'mode' => 'platform',
    ])->assertRedirect();

    expect($site->fresh()->email_sending_enabled)->toBeFalse();
    expect($provisioner->restarted)->toBe(['main']);
});

test('site email settings allow verified domain sender on Lifna relay', function (): void {
    config()->set('lifna.resend.api_key', 're_test');
    config()->set('lifna.resend.base_url', 'https://api.resend.test');

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'email_use_platform_relay' => true,
        'email_sending_enabled' => true,
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'jamespittam.com',
        'verified' => true,
        'domain_status' => 'verified',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'email-main-data',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };

    app()->instance(SiteProvisioningService::class, $provisioner);
    Http::fake([
        'https://api.resend.test/domains?limit=100' => Http::response([
            'object' => 'list',
            'data' => [],
        ]),
        'https://api.resend.test/domains' => Http::response([
            'id' => 'resend-domain-id',
            'name' => 'jamespittam.com',
            'status' => 'not_started',
            'records' => [
                [
                    'record' => 'SPF',
                    'name' => 'send',
                    'type' => 'TXT',
                    'value' => '"v=spf1 include:amazonses.com ~all"',
                    'status' => 'not_started',
                ],
            ],
        ], 201),
    ]);

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'email_sending_enabled' => '1',
        'mode' => 'platform',
        'relay_from_address' => 'info@jamespittam.com',
        'relay_from_name' => 'James Pittam',
    ])->assertRedirect();

    expect($site->fresh())
        ->email_use_platform_relay->toBeTrue()
        ->relay_from_address->toBe('info@jamespittam.com')
        ->relay_from_name->toBe('James Pittam')
        ->smtp_host->toBeNull()
        ->and($provisioner->restarted)->toBe(['main']);

    $relayDomain = $site->domains()->where('domain', 'jamespittam.com')->firstOrFail();
    expect($relayDomain->resend_domain_id)->toBe('resend-domain-id')
        ->and($relayDomain->resend_domain_status)->toBe('not_started')
        ->and($relayDomain->resend_dns_records)->toHaveCount(1);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.resend.test/domains'
        && $request['name'] === 'jamespittam.com');
});

test('site email settings reject unverified domain sender on Lifna relay', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'email_use_platform_relay' => true,
        'email_sending_enabled' => true,
    ]);

    $this->actingAs($user)->post(route('sites.email.save', $site->slug), [
        'email_sending_enabled' => '1',
        'mode' => 'platform',
        'relay_from_address' => 'info@unverified.example',
        'relay_from_name' => 'Unverified',
    ])->assertSessionHasErrors(['relay_from_address']);

    expect($site->fresh()->relay_from_address)->toBeNull();
});

test('site email relay domain verification checks Resend and restarts matching sender site', function (): void {
    config()->set('lifna.resend.api_key', 're_test');
    config()->set('lifna.resend.base_url', 'https://api.resend.test');

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->for($user)->create([
        'email_use_platform_relay' => true,
        'email_sending_enabled' => true,
        'relay_from_address' => 'info@jamespittam.com',
    ]);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'jamespittam.com',
        'verified' => true,
        'domain_status' => 'verified',
        'resend_domain_id' => 'domain_123',
        'resend_domain_status' => 'not_started',
        'resend_dns_records' => [
            [
                'record' => 'SPF',
                'name' => 'send',
                'type' => 'TXT',
                'value' => '"v=spf1 include:amazonses.com ~all"',
                'status' => 'not_started',
            ],
        ],
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'email-main-data',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $restarted = [];

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $this->restarted[] = $env->slug;

            return true;
        }
    };

    app()->instance(SiteProvisioningService::class, $provisioner);
    Http::fake([
        'https://api.resend.test/domains/domain_123' => Http::response([
            'id' => 'domain_123',
            'name' => 'jamespittam.com',
            'status' => 'verified',
            'records' => [
                [
                    'record' => 'SPF',
                    'name' => 'send',
                    'type' => 'TXT',
                    'value' => '"v=spf1 include:amazonses.com ~all"',
                    'status' => 'verified',
                ],
            ],
        ]),
        'https://api.resend.test/domains/domain_123/verify' => Http::response([
            'object' => 'domain',
            'id' => 'domain_123',
        ]),
    ]);

    $this->actingAs($user)
        ->post(route('sites.domains.relay.verify', [$site->slug, $domain->id]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($domain->fresh())
        ->resend_domain_status->toBe('verified')
        ->resend_check_error->toBeNull()
        ->and($provisioner->restarted)->toBe(['main']);

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.resend.test/domains/domain_123/verify'
        && $request->body() === '{}');
});

test('production environment urls use lifna domain without local port in production config', function (): void {
    config([
        'lifna.domain' => 'lifna.io',
        'lifna.local_port' => 8080,
    ]);

    $site = Site::factory()->create([
        'slug' => 'project',
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $service = app(EnvironmentService::class);

    $prod = $service->createProductionEnvironment($site);
    $dev = $service->createDevelopEnvironment($site);

    expect($prod->fresh()->url)->toBe('https://project.lifna.io');
    expect($dev->url)->toBe('https://develop.project.lifna.io');
});

test('open environment redirects first-time Drupal sites to the browser installer', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'slug' => 'installer-site',
    ]);

    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'url' => 'https://installer-site.lifna.io',
        'server_path' => 'installer-site-main-data',
    ]);

    $this->app->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function browserInstallPending(Environment $env): bool
        {
            return true;
        }
    });

    $this->actingAs($user)
        ->get(route('environments.open', [$site->slug, $env->slug]))
        ->assertRedirect('https://installer-site.lifna.io/core/install.php');
});

test('open environment redirects installed Drupal sites to the homepage', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $site = Site::factory()->create([
        'user_id' => $user->id,
        'slug' => 'installed-site',
    ]);

    $env = Environment::factory()->create([
        'site_id' => $site->id,
        'slug' => 'main',
        'url' => 'https://installed-site.lifna.io',
        'server_path' => 'installed-site-main-data',
    ]);

    $this->actingAs($user)
        ->get(route('environments.open', [$site->slug, $env->slug]))
        ->assertRedirect('https://installed-site.lifna.io');
});

test('traefik tenant routes are generated on secure entrypoint with lets encrypt', function (): void {
    $site = Site::factory()->create([
        'slug' => 'secure-site',
        'custom_domain' => 'www.secure-site.test',
        'custom_domain_verified' => true,
    ]);

    $site->environments()->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'https://secure-site.lifna.io',
        'status' => 'active',
        'is_primary' => true,
        'php_version' => '8.3',
        'server_path' => 'secure-site-main-data',
        'health_ok' => true,
    ]);

    $site->environments()->create([
        'name' => 'develop',
        'slug' => 'develop',
        'type' => 'development',
        'branch' => 'develop',
        'url' => 'https://develop.secure-site.lifna.io',
        'status' => 'active',
        'is_primary' => false,
        'php_version' => '8.3',
        'server_path' => 'secure-site-develop-data',
        'health_ok' => true,
        'custom_domain' => 'preview.secure-site.test',
        'custom_domain_verified' => true,
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');

    (new TraefikRouter($path))->regenerate();

    $yaml = file_get_contents($path);

    expect($yaml)
        ->toContain('Host(`secure-site.lifna.io`)')
        ->toContain('Host(`develop.secure-site.lifna.io`)')
        ->toContain('Host(`preview.secure-site.test`)')
        ->toContain('Host(`www.secure-site.test`)')
        ->toContain('- websecure')
        ->toContain('certResolver: letsencrypt')
        ->not->toContain('- web' . PHP_EOL);
});

test('traefik skips deleting sites and unverified custom domains', function (): void {
    $active = Site::factory()->create([
        'slug' => 'active-site',
        'custom_domain' => 'www.active-site.test',
        'custom_domain_verified' => false,
    ]);

    $active->environments()->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'https://active-site.lifna.io',
        'status' => 'active',
        'is_primary' => true,
        'php_version' => '8.3',
        'server_path' => 'active-site-main-data',
        'health_ok' => true,
    ]);

    $deleting = Site::factory()->create([
        'slug' => 'deleted-site',
        'status' => 'deleting',
    ]);

    $deleting->environments()->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'https://deleted-site.lifna.io',
        'status' => 'active',
        'is_primary' => true,
        'php_version' => '8.3',
        'server_path' => 'deleted-site-main-data',
        'health_ok' => true,
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');

    (new TraefikRouter($path))->regenerate();

    expect(file_get_contents($path))
        ->toContain('Host(`active-site.lifna.io`)')
        ->not->toContain('www.active-site.test')
        ->not->toContain('deleted-site.lifna.io');
});

test('traefik local tenant routes stay on plain web entrypoint', function (): void {
    $site = Site::factory()->create(['slug' => 'local-site']);

    $site->environments()->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'http://local-site.lifna.test:8080',
        'status' => 'active',
        'is_primary' => true,
        'php_version' => '8.3',
        'server_path' => 'local-site-main-data',
        'health_ok' => true,
    ]);

    $path = tempnam(sys_get_temp_dir(), 'lifna-traefik-');

    (new TraefikRouter($path))->regenerate();

    expect(file_get_contents($path))
        ->toContain('Host(`local-site.lifna.test`)')
        ->toContain('- web')
        ->not->toContain('websecure')
        ->not->toContain('certResolver: letsencrypt');
});

test('production provisioning failure is surfaced instead of marking env active', function (): void {
    $site = Site::factory()->create(['slug' => 'broken']);

    $stub = new class extends MockSiteProvisioningService
    {
        public function createEnvironment(Site $site, Environment $env): bool
        {
            $env->update([
                'status' => 'failed',
                'health_message' => 'runner image missing pdo_mysql',
            ]);

            return false;
        }
    };

    app()->instance(SiteProvisioningService::class, $stub);

    expect(fn () => app(EnvironmentService::class)->createProductionEnvironment($site))
        ->toThrow(RuntimeException::class, 'runner image missing pdo_mysql');

    expect($site->environments()->where('slug', 'main')->first()->status)->toBe('failed');
});

test('real provisioner fails github imports before docker when token is missing', function (): void {
    $site = Site::factory()->create([
        'slug' => 'missing-github-token',
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/private-drupal.git',
        'git_provider' => 'github',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'status' => 'provisioning',
        'server_path' => null,
    ]);

    $result = (new RealSiteProvisioningService)->createEnvironment($site, $env);

    expect($result)->toBeFalse();
    expect($env->fresh()->status)->toBe('failed');
    expect($env->fresh()->health_message)->toBe('GitHub token missing. Reconnect GitHub and retry provisioning.');
});

test('real provisioner branch list ignores bare origin remote refs', function (): void {
    $provisioner = new class extends RealSiteProvisioningService
    {
        public function parse(string $output): array
        {
            return $this->parseRemoteBranchRefs($output);
        }
    };

    expect($provisioner->parse("origin\norigin/HEAD\norigin/develop\norigin/main\n"))
        ->toBe(['develop', 'main']);
});

test('max 5 preview environments enforced', function (): void {
    $site = Site::factory()->create(['preview_env_count' => 0]);

    $service = app(EnvironmentService::class);

    // Create 5 preview environments
    for ($i = 1; $i <= 5; $i++) {
        $service->createPreviewEnvironment($site, "feature/branch-{$i}");
    }

    $site->refresh();
    expect($site->preview_env_count)->toBe(5);
    expect($site->canAddPreviewEnvironment())->toBeFalse();

    // Attempting a 6th should throw
    expect(fn () => $service->createPreviewEnvironment($site, 'feature/overflow'))
        ->toThrow(RuntimeException::class, 'Maximum preview environments reached');
});

test('creating preview environment increments preview count', function (): void {
    $site = Site::factory()->create(['preview_env_count' => 0]);

    app(EnvironmentService::class)->createPreviewEnvironment($site, 'feature/test-branch');

    $site->refresh();
    expect($site->preview_env_count)->toBe(1);
});

test('deleting preview environment decrements preview count', function (): void {
    $site = Site::factory()->create(['preview_env_count' => 0]);
    $service = app(EnvironmentService::class);

    $env = $service->createPreviewEnvironment($site, 'feature/to-delete');
    $site->refresh();
    expect($site->preview_env_count)->toBe(1);

    $service->deleteEnvironment($env);
    $site->refresh();
    expect($site->preview_env_count)->toBe(0);
});
