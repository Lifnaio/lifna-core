<?php

use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Http;

function repositoryConnectUser(): User
{
    $user = User::factory()->create(['account_type' => 'customer', 'github_id' => '1', 'github_connected_at' => now()]);
    $user->github_token = 'gho_connected_token';
    $user->save();

    return $user;
}

function starterSite(User $user): array
{
    $site = Site::factory()->for($user)->create(['slug' => 'pottery', 'type' => 'new']);
    $main = Environment::factory()->for($site)->create([
        'name' => 'main', 'slug' => 'main', 'branch' => 'main', 'server_path' => 'lifna-pottery-main-data',
    ]);
    $develop = Environment::factory()->for($site)->create([
        'name' => 'develop', 'slug' => 'develop', 'type' => 'development', 'branch' => 'develop', 'server_path' => 'lifna-pottery-develop-data',
    ]);

    return [$site, $main, $develop];
}

/** Every backup completes and verifies unless told otherwise; records which environments were backed up. */
function verifiedBackups(string $outcome = 'verified'): ArrayObject
{
    $backedUp = new ArrayObject;
    $fake = Mockery::mock(BackupService::class);
    $fake->shouldReceive('createManualBackup')->andReturnUsing(function (Site $site, Environment $env) use ($backedUp, $outcome): Backup {
        $backedUp[] = $env->slug;
        if ($outcome === 'throws') {
            throw new RuntimeException('Database dump failed: disk full');
        }

        return (new Backup)->forceFill([
            'id' => 40 + count($backedUp),
            'status' => $outcome === 'failed' ? 'failed' : 'complete',
            'verified_at' => $outcome === 'verified' ? now() : null,
        ]);
    });
    app()->instance(BackupService::class, $fake);

    return $backedUp;
}

function fakeGitHubRepository(string $defaultBranch = 'main'): void
{
    Http::fake([
        'https://api.github.com/repos/acme/pottery' => Http::response([
            'full_name' => 'acme/pottery',
            'clone_url' => 'https://github.com/acme/pottery.git',
            'default_branch' => $defaultBranch,
            'private' => true,
        ], 200),
        'https://api.github.com/user/repos*' => Http::response([
            ['full_name' => 'acme/pottery', 'clone_url' => 'https://github.com/acme/pottery.git', 'default_branch' => 'main', 'private' => true],
        ], 200),
        '*' => Http::response([], 200),
    ]);
}

/** A provisioner whose remote already has $branches, recording every connect and push. */
function connectingProvisioner(array $branches = [], bool $succeeds = true, string $failOutput = 'fatal: could not read from remote repository', bool $pushSucceeds = true): MockSiteProvisioningService
{
    $provisioner = new class($branches, $succeeds, $failOutput, $pushSucceeds) extends MockSiteProvisioningService
    {
        public array $connected = [];

        public array $pushed = [];

        public array $finished = [];

        public array $order = [];

        public function __construct(private readonly array $branches, private readonly bool $succeeds, private readonly string $failOutput, private readonly bool $pushSucceeds) {}

        public function connectRepository(Environment $env): array
        {
            $this->connected[] = [$env->slug, $env->site->git_remote_url];
            $this->order[] = "connect {$env->slug}";

            return $this->succeeds
                ? ['success' => true, 'output' => '', 'branches' => $this->branches]
                : ['success' => false, 'output' => $this->failOutput, 'branches' => []];
        }

        public function finishRepositoryConnection(Environment $env, bool $rollBack): array
        {
            $this->finished[] = [$env->slug, $rollBack ? 'rollback' : 'keep'];

            return ['success' => true, 'output' => ''];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            if (($args[0] ?? null) === 'push') {
                $this->order[] = "push {$env->slug}";
                if (! $this->pushSucceeds) {
                    return ['success' => false, 'output' => 'remote: Permission denied', 'exit_code' => 1];
                }
                $this->pushed[] = [$env->slug, end($args)];
            }

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    return $provisioner;
}

beforeEach(function (): void {
    $this->backedUp = verifiedBackups();
});

test('connecting an empty GitHub repository pushes each environment and links the site', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'build']) . '#repository');

    $site->refresh();
    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($site->type)->toBe('github')
        ->and($site->git_provider)->toBe('github')
        ->and($site->git_remote_url)->toBe('https://github.com/acme/pottery.git')
        ->and($site->git_default_branch)->toBe('main')
        ->and($site->getGitTokenDecrypted())->toBe('gho_connected_token')
        ->and($provisioner->connected)->toBe([['main', 'https://github.com/acme/pottery.git'], ['develop', 'https://github.com/acme/pottery.git']])
        ->and($provisioner->pushed)->toBe([['main', 'main'], ['develop', 'develop']])
        ->and($provisioner->order)->toBe(['connect main', 'connect develop', 'push main', 'push develop'])
        ->and($provisioner->finished)->toBe([['main', 'keep'], ['develop', 'keep']])
        ->and($this->backedUp->getArrayCopy())->toBe(['main', 'develop'])
        ->and($action->metadata['backups'])->toBe(['1' => 41, '2' => 42])
        ->and($action->status)->toBe('success')
        ->and($action->message)->toContain('pushed this site\'s code')
        ->and($action->type_label)->toBe('Connect repository')
        ->and(json_encode($action->metadata))->not->toContain('gho_connected_token');
});

test('connecting a repository with code backs up production and moves it to the default branch', function (): void {
    fakeGitHubRepository(defaultBranch: 'trunk');
    $provisioner = connectingProvisioner(branches: ['trunk']);
    $user = repositoryConnectUser();
    [$site, $main, $develop] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertSessionHasNoErrors();

    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($provisioner->pushed)->toBe([])
        ->and($main->refresh()->branch)->toBe('trunk')
        ->and($develop->refresh()->branch)->toBe('develop')
        ->and($site->refresh()->git_default_branch)->toBe('trunk')
        ->and($action->status)->toBe('success')
        ->and($action->message)->toContain('next deploy of each environment will replace its code')
        ->and($action->message)->toContain('Every environment was backed up first')
        ->and($action->message)->toContain('develop (develop)');
});

test('a failed connection leaves the site without a repository and says why in settings', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner(succeeds: false);
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery']);

    $site->refresh();
    expect($site->type)->toBe('new')
        ->and($site->git_remote_url)->toBeNull()
        ->and($site->git_provider)->toBeNull()
        ->and($site->getGitTokenDecrypted())->toBeNull()
        ->and(Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole()->status)->toBe('failed')
        ->and($provisioner->finished)->toBe([['main', 'rollback']]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'build']))
        ->assertOk()
        ->assertSee('and the site is unchanged')
        ->assertSee('could not read from remote repository');
});

test('a site that already deploys from a repository cannot connect another', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/old.git']);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertSessionHasErrors(['github_repository' => 'This site already deploys from a repository.']);

    expect($site->refresh()->git_remote_url)->toBe('https://github.com/acme/old.git')
        ->and($provisioner->connected)->toBe([]);
});

test('sites on the customer\'s own server connect through their Pod like shared sites', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    [$site] = starterSite($user);
    $site->update(['hosting' => 'dedicated']);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertSessionHasNoErrors();

    expect($provisioner->connected)->toHaveCount(2)
        ->and($site->refresh()->git_remote_url)->toBe('https://github.com/acme/pottery.git');
});

test('nothing changes when an environment cannot be backed up and verified', function (string $outcome, string $why): void {
    fakeGitHubRepository();
    $this->backedUp = verifiedBackups($outcome);
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    [$site, $main] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery']);

    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toStartWith('Nothing was changed')
        ->and($action->message)->toContain($why)
        ->and($provisioner->connected)->toBe([])
        ->and($provisioner->finished)->toBe([])
        ->and($site->refresh()->git_remote_url)->toBeNull()
        ->and($main->refresh()->branch)->toBe('main');
})->with([
    'failed' => ['failed', 'did not complete'],
    'unverified' => ['unverified', 'could not be verified'],
    'error' => ['throws', 'disk full'],
]);

test('a push that fails rolls back settings, branches and every checkout', function (): void {
    fakeGitHubRepository(defaultBranch: 'trunk');
    $provisioner = connectingProvisioner(pushSucceeds: false);
    $user = repositoryConnectUser();
    [$site, $main, $develop] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery']);

    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($action->status)->toBe('failed')
        ->and($action->message)->toContain('Permission denied')
        ->and($action->message)->toContain('put back as it was')
        ->and($provisioner->finished)->toBe([['main', 'rollback'], ['develop', 'rollback']])
        ->and($site->refresh()->git_remote_url)->toBeNull()
        ->and($site->type)->toBe('new')
        ->and($main->refresh()->branch)->toBe('main')
        ->and($develop->refresh()->branch)->toBe('develop');
});

test('files that look like credentials stop the connection before anything is pushed', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner(succeeds: false, failOutput: "LIFNA_SENSITIVE:.env\nLIFNA_SENSITIVE:web/modules/custom/shop/keys.pem\n");
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery']);

    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($action->message)->toContain('Nothing was pushed')
        ->and($action->message)->toContain('.env, web/modules/custom/shop/keys.pem')
        ->and($provisioner->pushed)->toBe([])
        ->and($provisioner->finished)->toBe([['main', 'rollback']]);
});

test('a repository cannot be connected while a deploy is running', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    [$site, $main] = starterSite($user);
    $main->update(['status' => 'deploying']);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertSessionHasErrors(['github_repository' => 'A deploy is running on this site. Connect the repository once it has finished.']);

    expect($provisioner->connected)->toBe([]);
});

test('deploys refuse to start while a repository is being connected', function (): void {
    $user = repositoryConnectUser();
    [$site, $main] = starterSite($user);
    Action::create(['site_id' => $site->id, 'user_id' => $user->id, 'type' => 'connect_repository', 'status' => 'running', 'started_at' => now()]);

    $deployment = app(DeploymentService::class)->deploy($site, $main, 'main', $user);

    expect($deployment->status)->toBe('failed')
        ->and($deployment->log)->toContain('A repository is being connected to this site')
        ->and($main->refresh()->status)->not->toBe('deploying');
});

test('people who cannot change the site cannot connect a repository', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    [$site] = starterSite(User::factory()->create());

    $this->actingAs(repositoryConnectUser())
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertForbidden();

    expect($provisioner->connected)->toBe([]);
});

test('site settings offer the user\'s repositories for a site without one', function (): void {
    fakeGitHubRepository();
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'build']))
        ->assertOk()
        ->assertSee('id="repository"', false)
        ->assertSee(route('sites.repository.connect', $site->slug), false)
        ->assertSee('<option value="acme/pottery">', false)
        ->assertSee('Connect repository');
});

test('site settings ask people without GitHub to connect it and come back', function (): void {
    config()->set('lifna.github.client_id', 'client');
    config()->set('lifna.github.client_secret', 'secret');
    $user = User::factory()->create(['account_type' => 'customer']);
    [$site] = starterSite($user);

    $connectUrl = route('github.connect', ['return_to' => 'sites.settings', 'site' => $site->slug]);
    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'build']))
        ->assertOk()
        ->assertSee(e($connectUrl), false);

    $this->actingAs($user)->get($connectUrl)->assertRedirect();
    expect(session('github_oauth_return_to'))->toBe('sites.settings:' . $site->slug);
});

test('site settings show the repository a site deploys from', function (): void {
    $user = repositoryConnectUser();
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/pottery.git']);
    Environment::factory()->for($site)->create(['branch' => 'trunk']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'build']))
        ->assertOk()
        ->assertSee('https://github.com/acme/pottery', false)
        ->assertSee('trunk')
        ->assertDontSee(route('sites.repository.connect', $site->slug), false);
});
