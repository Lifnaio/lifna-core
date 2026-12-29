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
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    // Laravel Cloud: no Docker on Core, so every environment has to land on a Pod.
    config(['lifna.pod.enabled' => true, 'lifna.docker.enabled' => false]);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        public array $calls = [];

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = $operation;

            return ['success' => true, 'result' => ['docroot' => '/var/www/html/web', 'healthy' => true], 'error' => null, 'job' => new PodJob(['job_id' => 'test', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new RealSiteProvisioningService));
});

test('a starter site created on a Core without Docker is provisioned on the owner\'s own Pod', function (): void {
    $user = User::factory()->create();
    $pod = Server::factory()->create(['slug' => 'pod-1', 'pool' => 'shared', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $pod->id])
        ->assertRedirect();

    $site = Site::where('slug', 'acme')->firstOrFail();
    ProvisionSiteJob::dispatchSync($site);

    $site->refresh();
    $env = $site->environments()->first();
    expect($site->status)->toBe('active')
        ->and($env->server->slug)->toBe('pod-1')
        ->and($site->db_driver)->toBe('mariadb')
        ->and($this->runner->calls)->toContain('database.ensure')
        ->and($this->runner->calls)->toContain('environment.ensure');

    $this->actingAs($user)->get(route('sites.show', 'acme'))->assertOk();
});

test('on a Core without Docker a new site needs a server of its owner\'s; Lifna\'s pooled servers take no new sites', function (): void {
    $user = User::factory()->create();
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasErrors(['server_id' => 'Pick one of your servers for this site, or order one first.']);

    $pending = Server::factory()->create(['pool' => 'shared', 'status' => 'pending', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1']]);
    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $pending->id])
        ->assertSessionHasErrors('server_id');

    $someoneElses = Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme', 'hosting' => 'dedicated', 'server_id' => $someoneElses->id])
        ->assertSessionHasErrors('server_id');

    expect(Site::count())->toBe(0);
});

test('a Core without Docker refuses git-based sites until a Pod can fetch git and run MariaDB', function (): void {
    $user = User::factory()->create();
    $pod = Server::factory()->create(['name' => 'pod-1', 'pool' => 'shared', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1']]);

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'github', 'name' => 'Acme', 'slug' => 'acme', 'github_repository' => 'acme/site', 'hosting' => 'dedicated', 'server_id' => $pod->id])
        ->assertSessionHasErrors(['server_id' => 'pod-1 needs an agent update to host this site. Re-run the Pod installer on it, then try again.']);
});

test('a GitHub site created on a Core without Docker is cloned onto a Pod with MariaDB', function (): void {
    $user = User::factory()->create(['github_connected_at' => now(), 'github_token' => 'gho_user']);
    $pod = Server::factory()->create(['slug' => 'pod-1', 'pool' => 'shared', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1']]);
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('repository')->andReturn(['clone_url' => 'https://github.com/acme/site.git', 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => true]);
    $github->shouldReceive('userToken')->andReturn(null);
    $github->shouldReceive('usesGitHubApp')->andReturn(false);
    $github->shouldReceive('ensurePushWebhook');
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'github', 'name' => 'Acme', 'slug' => 'acme', 'github_repository' => 'acme/site', 'hosting' => 'dedicated', 'server_id' => $pod->id])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    // The sync test queue has already run ProvisionSiteJob.
    $site = Site::where('slug', 'acme')->firstOrFail();
    expect($site->status)->toBe('active')
        ->and($site->db_driver)->toBe('mariadb')
        ->and($site->environments()->first()->server->slug)->toBe('pod-1')
        ->and($this->runner->calls)->toBe(['database.ensure', 'git.fetch', 'environment.ensure']);
});

test('without pooled hosting the new site page asks where it runs, offers only the owner\'s servers and shows costs', function (): void {
    Server::factory()->create(['pool' => 'shared', 'status' => 'active', 'capabilities' => ['environment.ensure@1']]);
    $user = User::factory()->create();
    $old = Server::factory()->create(['name' => 'Old agent', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1']]);
    $new = Server::factory()->create(['name' => 'New agent', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1']]);

    $page = $this->actingAs($user)->get(route('sites.create'))->assertOk();
    $html = $page->getContent();

    expect($html)->not->toMatch('/value="github"[^>]*disabled/')
        ->and($html)->toMatch('/value="' . $old->id . '"[^>]*data-github-ready="0"/')
        ->and($html)->toMatch('/value="' . $new->id . '"[^>]*data-github-ready="1"/')
        ->and($html)->toContain('data-where-it-runs')
        ->and($html)->not->toMatch('/<input[^>]*value="shared"/');
    $page->assertSee('Needs a Pod agent update before it can host sites from GitHub.')
        ->assertSee('Review and costs')
        ->assertSee('No charge yet. Workspace plan prices are still being confirmed.');
});

test('a GitHub site can be created on a dedicated server whose agent can host it', function (): void {
    $user = User::factory()->create(['github_connected_at' => now(), 'github_token' => 'gho_user']);
    $old = Server::factory()->create(['name' => 'Old agent', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1']]);
    $new = Server::factory()->create(['slug' => 'mine', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'git.fetch@1', 'database.ensure@1']]);
    $github = Mockery::mock(GitHubService::class);
    $github->shouldReceive('repository')->andReturn(['clone_url' => 'https://github.com/acme/site.git', 'full_name' => 'acme/site', 'default_branch' => 'main', 'private' => true]);
    $github->shouldReceive('userToken')->andReturn(null);
    $github->shouldReceive('usesGitHubApp')->andReturn(false);
    $github->shouldReceive('ensurePushWebhook');
    $github->shouldReceive('siteToken')->andReturn('ghs_repotoken123');
    app()->instance(GitHubService::class, $github);
    $post = ['starter' => 'github', 'name' => 'Acme', 'slug' => 'acme', 'github_repository' => 'acme/site', 'hosting' => 'dedicated'];

    $this->actingAs($user)->post(route('sites.store'), $post + ['server_id' => $old->id])
        ->assertSessionHasErrors(['server_id' => 'Old agent needs an agent update to host this site. Re-run the Pod installer on it, then try again.']);

    $this->actingAs($user)->post(route('sites.store'), $post + ['server_id' => $new->id])->assertSessionHasNoErrors();

    $site = Site::where('slug', 'acme')->firstOrFail();
    expect($site->db_driver)->toBe('mariadb')
        ->and($site->environments()->first()->server->slug)->toBe('mine')
        ->and($this->runner->calls)->toBe(['database.ensure', 'git.fetch', 'environment.ensure']);
});

test('a Core with Docker keeps creating MariaDB sites without needing a Pod', function (): void {
    // CI machines have Docker, so letting this job run would build a whole Drupal site there.
    Queue::fake([ProvisionSiteJob::class]);
    config(['lifna.docker.enabled' => true, 'lifna.pod.enabled' => false]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), ['starter' => 'drupal/cms', 'name' => 'Acme', 'slug' => 'acme'])
        ->assertSessionHasNoErrors();

    expect(Site::where('slug', 'acme')->value('db_driver'))->toBe('mariadb');
    Queue::assertPushed(ProvisionSiteJob::class, 1);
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

test('a first site with no server yet is pointed at adding one, and the least busy ready server is picked for you', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('sites.create'))->assertOk()
        ->assertSee('data-no-servers', false)
        ->assertSee(route('servers.create', ['return_to' => 'sites.create']), false);

    $busy = Server::factory()->create(['name' => 'busy', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);
    Environment::factory()->count(2)->create(['server_id' => $busy->id]);
    $quiet = Server::factory()->create(['name' => 'quiet', 'status' => 'active', 'user_id' => $user->id, 'capabilities' => ['environment.ensure@1', 'database.ensure@1']]);

    $html = (string) $this->actingAs($user)->get(route('sites.create'))->getContent();
    expect($html)->toMatch('/value="' . $quiet->id . '"[^>]*checked/')
        ->not->toMatch('/value="' . $busy->id . '"[^>]*checked/');
});
