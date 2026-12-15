<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\GitHubService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RealSiteProvisioningService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;

beforeEach(function (): void {
    // Laravel Cloud: no Docker on Core, so every environment has to land on a Pod.
    config(['lifna.pod.enabled' => true, 'lifna.docker.enabled' => false]);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true): array
        {
            $this->calls[] = $operation;

            return ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true], 'error' => null, 'job' => new PodJob(['job_id' => 'test', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new RealSiteProvisioningService));
});

test('a starter site created on a Core without Docker is provisioned on a Pod', function (): void {
    Server::factory()->create(['slug' => 'pod-1', 'pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertRedirect();

    $site = Site::where('slug', 'acme')->firstOrFail();
    ProvisionSiteJob::dispatchSync($site);

    $site->refresh();
    $env = $site->environments()->first();
    expect($site->status)->toBe('active')
        ->and($env->server->slug)->toBe('pod-1')
        ->and($site->db_driver)->toBe('sqlite')
        ->and($this->runner->calls)->toContain('environment.ensure');

    $this->actingAs($user)->get(route('sites.show', 'acme'))->assertOk();
});

test('a Core without Docker refuses new sites until a Pod can take them', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasErrors(['starter' => 'No server is ready to host new sites yet. An administrator needs to add a Pod on the Servers page.']);

    Server::factory()->create(['pool' => 'shared', 'status' => 'pending', 'capabilities' => ['environment.ensure@1']]);
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1'], 'user_id' => $user->id]);
    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasErrors('starter');

    config(['lifna.pod.enabled' => false]);
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasErrors('starter');

    expect(Site::count())->toBe(0);
});

test('a Core without Docker refuses git-based sites until a Pod can fetch git and run MariaDB', function (): void {
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'github', 'name' => 'Acme', 'slug' => 'acme', 'github_repository' => 'acme/site'])
        ->assertSessionHasErrors(['starter' => "Sites from a git repository can't be hosted yet. Start from a Drupal starter instead."]);
});

test('a GitHub site created on a Core without Docker is cloned onto a Pod with MariaDB', function (): void {
    Server::factory()->create(['slug' => 'pod-1', 'pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1']]);
    $user = User::factory()->create(['github_connected_at' => now(), 'github_token' => 'gho_user']);
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('repository')->andReturn(['clone_url' => 'https://github.com/acme/site.git', 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => true]);
    $github->shouldReceive('userToken')->andReturn(null);
    $github->shouldReceive('usesGitHubApp')->andReturn(false);
    $github->shouldReceive('ensurePushWebhook');
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'github', 'name' => 'Acme', 'slug' => 'acme', 'github_repository' => 'acme/site'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    // The sync test queue has already run ProvisionSiteJob.
    $site = Site::where('slug', 'acme')->firstOrFail();
    expect($site->status)->toBe('active')
        ->and($site->db_driver)->toBe('mariadb')
        ->and($site->environments()->first()->server->slug)->toBe('pod-1')
        ->and($this->runner->calls)->toBe(['database.ensure', 'git.fetch', 'environment.ensure']);
});

test('the new site page disables Import from GitHub while no Pod can host it', function (): void {
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $user = User::factory()->create();

    $page = $this->actingAs($user)->get(route('sites.create'))
        ->assertOk()
        ->assertSee('Not available yet')
        ->assertSee("Sites from a git repository can't be hosted yet.");
    expect($page->getContent())->toMatch('/value="github"[^>]*disabled/');

    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1']]);
    $this->actingAs($user)->get(route('sites.create'))
        ->assertOk()
        ->assertDontSee('Not available yet');
});

test('a Core with Docker keeps creating MariaDB sites without needing a Pod', function (): void {
    config(['lifna.docker.enabled' => true, 'lifna.pod.enabled' => false]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasNoErrors();

    expect(Site::where('slug', 'acme')->value('db_driver'))->toBe('mariadb');
});

test('the servers page says a Core without Docker cannot host sites while Pods are off', function (): void {
    config(['lifna.pod.enabled' => false]);
    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    $this->actingAs($admin)->get(route('admin.servers'))
        ->assertOk()
        ->assertSee("This host can't run sites", false)
        ->assertDontSee('Until then every site runs on this host');
});
