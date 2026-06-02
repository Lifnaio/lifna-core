<?php

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\MockSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\TraefikRouter;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('main and develop branch mapping', function () {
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

test('production environment urls use lifna domain without local port in production config', function () {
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

test('open environment redirects first-time Drupal sites to the browser installer', function () {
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

test('open environment redirects installed Drupal sites to the homepage', function () {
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

test('traefik tenant routes are generated on secure entrypoint with lets encrypt', function () {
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

test('traefik skips deleting sites and unverified custom domains', function () {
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

test('traefik local tenant routes stay on plain web entrypoint', function () {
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

test('production provisioning failure is surfaced instead of marking env active', function () {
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

test('real provisioner fails github imports before docker when token is missing', function () {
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

test('max 5 preview environments enforced', function () {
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

test('creating preview environment increments preview count', function () {
    $site = Site::factory()->create(['preview_env_count' => 0]);

    app(EnvironmentService::class)->createPreviewEnvironment($site, 'feature/test-branch');

    $site->refresh();
    expect($site->preview_env_count)->toBe(1);
});

test('deleting preview environment decrements preview count', function () {
    $site = Site::factory()->create(['preview_env_count' => 0]);
    $service = app(EnvironmentService::class);

    $env = $service->createPreviewEnvironment($site, 'feature/to-delete');
    $site->refresh();
    expect($site->preview_env_count)->toBe(1);

    $service->deleteEnvironment($env);
    $site->refresh();
    expect($site->preview_env_count)->toBe(0);
});
