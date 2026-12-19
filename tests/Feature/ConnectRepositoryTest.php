<?php

use App\Models\Action;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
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
function connectingProvisioner(array $branches = [], bool $succeeds = true): MockSiteProvisioningService
{
    $provisioner = new class($branches, $succeeds) extends MockSiteProvisioningService
    {
        public array $connected = [];

        public array $pushed = [];

        public function __construct(private readonly array $branches, private readonly bool $succeeds) {}

        public function connectRepository(Environment $env): array
        {
            $this->connected[] = [$env->slug, $env->site->git_remote_url];

            return $this->succeeds
                ? ['success' => true, 'output' => '', 'branches' => $this->branches]
                : ['success' => false, 'output' => 'fatal: could not read from remote repository', 'branches' => []];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            if (($args[0] ?? null) === 'push') {
                $this->pushed[] = [$env->slug, end($args)];
            }

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    return $provisioner;
}

test('connecting an empty GitHub repository pushes each environment and links the site', function (): void {
    fakeGitHubRepository();
    $provisioner = connectingProvisioner();
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertRedirect(route('sites.settings', $site->slug) . '#repository');

    $site->refresh();
    $action = Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole();
    expect($site->type)->toBe('github')
        ->and($site->git_provider)->toBe('github')
        ->and($site->git_remote_url)->toBe('https://github.com/acme/pottery.git')
        ->and($site->git_default_branch)->toBe('main')
        ->and($site->getGitTokenDecrypted())->toBe('gho_connected_token')
        ->and($provisioner->connected)->toBe([['main', 'https://github.com/acme/pottery.git'], ['develop', 'https://github.com/acme/pottery.git']])
        ->and($provisioner->pushed)->toBe([['main', 'main'], ['develop', 'develop']])
        ->and($action->status)->toBe('success')
        ->and($action->message)->toContain('pushed this site\'s code')
        ->and($action->type_label)->toBe('Connect repository')
        ->and(json_encode($action->metadata))->not->toContain('gho_connected_token');
});

test('connecting a repository with code backs up production and moves it to the default branch', function (): void {
    fakeGitHubRepository(defaultBranch: 'trunk');
    $provisioner = connectingProvisioner(branches: ['trunk']);
    $this->mock(BackupService::class)
        ->shouldReceive('createManualBackup')
        ->once()
        ->andReturn((new Backup)->forceFill(['id' => 42, 'status' => 'complete']));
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
        ->and($action->message)->toContain('backup #42')
        ->and($action->message)->toContain('develop (develop)');
});

test('a failed connection leaves the site without a repository and says why in settings', function (): void {
    fakeGitHubRepository();
    connectingProvisioner(succeeds: false);
    $user = repositoryConnectUser();
    [$site] = starterSite($user);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery']);

    $site->refresh();
    expect($site->type)->toBe('new')
        ->and($site->git_remote_url)->toBeNull()
        ->and($site->git_provider)->toBeNull()
        ->and($site->getGitTokenDecrypted())->toBeNull()
        ->and(Action::where('site_id', $site->id)->where('type', 'connect_repository')->sole()->status)->toBe('failed');

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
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

test('sites on the customer\'s own server cannot connect a repository yet', function (): void {
    fakeGitHubRepository();
    connectingProvisioner();
    $user = repositoryConnectUser();
    [$site] = starterSite($user);
    $site->update(['hosting' => 'dedicated']);

    $this->actingAs($user)
        ->post(route('sites.repository.connect', $site->slug), ['github_repository' => 'acme/pottery'])
        ->assertSessionHasErrors(['github_repository' => 'Connecting a repository is not available yet for sites on your own server.']);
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

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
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
    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee(e($connectUrl), false);

    $this->actingAs($user)->get($connectUrl)->assertRedirect();
    expect(session('github_oauth_return_to'))->toBe('sites.settings:' . $site->slug);
});

test('site settings show the repository a site deploys from', function (): void {
    $user = repositoryConnectUser();
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/pottery.git']);
    Environment::factory()->for($site)->create(['branch' => 'trunk']);

    $this->actingAs($user)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('https://github.com/acme/pottery', false)
        ->assertSee('trunk')
        ->assertDontSee(route('sites.repository.connect', $site->slug), false);
});
