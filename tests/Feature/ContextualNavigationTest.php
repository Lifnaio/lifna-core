<?php

use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteOverview;
use App\Services\TeamService;

test('team pages show the team sidebar and keep section links out of the header', function (): void {
    config(['lifna.pod.enabled' => true]);
    $owner = User::factory()->create(['account_type' => 'customer']);
    $team = app(TeamService::class)->create($owner, 'Meridian Studio');

    $html = (string) $this->actingAs($owner)->withSession(['current_team_id' => $team->id])->get(route('teams.show', $team))->assertOk()->getContent();

    expect($html)->toContain('data-workspace-nav')
        ->toContain('aria-label="Open team navigation"')
        ->toContain('data-team-identity')
        ->toContain('href="' . route('teams.settings', $team) . '"')
        ->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Usage and billing</span>')
        ->not->toContain('data-site-nav')
        // A shared-only workspace has no servers to manage.
        ->not->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Servers</span>');
});

test('the servers item appears once the workspace has dedicated hosting', function (): void {
    config(['lifna.pod.enabled' => true]);
    $owner = User::factory()->create(['account_type' => 'customer']);
    Server::factory()->dedicatedFor($owner)->create();

    $this->actingAs($owner)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('<span data-sidebar-label class="min-w-0 flex-1 truncate">Servers</span>', false);
});

test('account pages get their own sidebar with the account sections and a way back to all sites', function (): void {
    $user = User::factory()->create(['account_type' => 'customer', 'name' => 'Ava Morgan']);

    $html = (string) $this->actingAs($user)->get(route('account.show', ['tab' => 'security']))->assertOk()->getContent();

    expect($html)->toContain('data-account-nav')
        ->not->toContain('data-site-nav')
        ->toContain('data-all-sites')
        ->toContain('data-account-identity')
        ->toMatch('/href="' . preg_quote(route('account.show', ['tab' => 'security']), '/') . '"\s+data-nav-item\s+aria-current="page"/')
        ->toContain('id="account-menu-button"')
        ->toContain('data-theme-toggle');

    // Help pages are not part of a site or the account, so they keep the team sidebar.
    expect((string) $this->actingAs($user)->get(route('support.index'))->getContent())->toContain('data-workspace-nav');
});

test('the site sidebar leads back to all sites and names the hosting', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['name' => 'Kestrel Ceramics', 'slug' => 'kestrel', 'hosting' => 'shared']);

    $html = (string) $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect($html)->toMatch('/href="' . preg_quote(route('sites.index'), '/') . '"[^>]*data-all-sites|data-all-sites[^>]*href="' . preg_quote(route('sites.index'), '/') . '"/s')
        ->toContain('Lifna’s server')
        ->not->toContain('data-workspace-nav');
});

test('recent activity includes deployments, newest first, without listing deploy actions twice', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'abc1234def',
        'commit_message' => "Update opening hours\nmore", 'status' => 'failed', 'trigger' => 'manual', 'steps' => [],
    ]);
    Action::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'deploy', 'status' => 'failed']);

    $recent = app(SiteOverview::class)->recent($site);

    expect($recent)->toHaveCount(1)
        ->and($recent[0]['status'])->toBe('failed')
        ->and($recent[0]['title'])->toContain('failed')
        ->and($recent[0]['detail'])->toContain('Update opening hours')
        ->and($recent[0]['detail'])->toContain('abc1234');
});

test('environments that never deployed successfully are not shown as live', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $failed = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $building = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'dev']);
    $live = Environment::factory()->for($site)->create(['type' => 'preview', 'slug' => 'pr-1']);
    foreach ([[$failed, 'failed'], [$building, 'running'], [$live, 'failed'], [$live, 'success']] as [$env, $status]) {
        Deployment::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'commit_hash' => 'a1', 'status' => $status, 'trigger' => 'manual', 'steps' => []]);
    }

    expect(app(SiteOverview::class)->notLiveEnvironments($site))->toBe([
        $building->id => ['neutral', 'Not live yet'],
        $failed->id => ['danger', 'First deploy failed'],
    ]);
});

test('a failed first deployment does not claim an earlier version is still running', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'Production']);
    $deployment = Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'a1b2c3d4',
        'status' => 'failed', 'trigger' => 'manual', 'steps' => [],
    ]);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertSee('so nothing is live there yet')
        ->assertDontSee('previous version is still running');
});

test('people who may only look at a site get no Settings or Domains link', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $viewer = User::factory()->create(['account_type' => 'customer']);
    $team = app(TeamService::class)->create($owner, 'Meridian Studio');
    $team->members()->attach($viewer->id, ['role' => App\Enums\TeamRole::Viewer]);
    $site = Site::factory()->for($owner)->create(['team_id' => $team->id, 'slug' => 'kestrel']);

    $html = (string) $this->actingAs($viewer)->withSession(['current_team_id' => $team->id])
        ->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect($html)->not->toMatch('/href="' . preg_quote(route('sites.settings', $site->slug), '/') . '"\s+data-nav-item/')
        ->not->toMatch('/href="' . preg_quote(route('sites.domains', $site->slug), '/') . '"\s+data-nav-item/');

    $ownerHtml = (string) $this->actingAs($owner)->withSession(['current_team_id' => $team->id])
        ->get(route('sites.show', $site->slug))->assertOk()->getContent();

    expect($ownerHtml)->toMatch('/href="' . preg_quote(route('sites.settings', $site->slug), '/') . '"\s+data-nav-item/');
});

test('routine cron runs stay out of the overview activity but failed ones show', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    Action::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'cron', 'status' => 'success']);
    Action::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'cron', 'status' => 'failed']);

    $recent = app(SiteOverview::class)->recent($site);

    expect($recent)->toHaveCount(1)->and($recent[0]['status'])->toBe('failed');
});

test('the sites list counts and orders sites by what their cards say needs a person', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $quiet = Site::factory()->for($user)->create(['name' => 'Quiet Shop', 'slug' => 'quiet', 'status' => 'active', 'created_at' => now()]);
    $quietProd = Environment::factory()->for($quiet)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()]);
    Deployment::create(['site_id' => $quiet->id, 'environment_id' => $quietProd->id, 'branch' => 'main', 'commit_hash' => 'a1', 'status' => 'success', 'trigger' => 'manual', 'steps' => []]);
    // Older, and only the installer is outstanding: the card asks for it, so the count and the order must too.
    $setup = Site::factory()->for($user)->create(['name' => 'Setup Pending', 'slug' => 'setup', 'status' => 'active', 'created_at' => now()->subDays(3)]);
    Environment::factory()->for($setup)->create(['type' => 'production', 'slug' => 'main']);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('1 needs attention')
        ->assertSeeInOrder(['data-site-card="setup"', 'data-site-card="quiet"'], false);

    $this->actingAs($user)->get(route('sites.index', ['show' => 'attention']))
        ->assertSee('data-site-card="setup"', false)
        ->assertDontSee('data-site-card="quiet"', false);
});

test('an environment whose only deploy failed is not called live, and shows that deploy as its last', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'drupal_installed_at' => now()]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'a1', 'status' => 'failed', 'trigger' => 'manual', 'steps' => []]);

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'main']))
        ->assertOk()
        ->assertSee('First deploy failed')
        ->assertDontSee('Health checks passing')
        ->assertSeeInOrder(['Last deploy', 'Failed']);
});

test('a test environment is titled by what it is', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop']);

    $this->actingAs($user)->get(route('environments.show', [$site->slug, 'develop']))
        ->assertOk()
        ->assertSee('<h1', false)
        ->assertSeeInOrder(['<h1', 'Test', '</h1>'], false);
});

test('error pages are branded, theme-aware and offer a way back', function (): void {
    $this->get('/this-address-does-not-exist')
        ->assertNotFound()
        ->assertSee('data-error-page="404"', false)
        ->assertSee('Page not found')
        ->assertSee('Go to your sites')
        ->assertSee('lifnaSetTheme', false);
});

test('the environment picked on one page carries to the other sections, but not to the whole-site pages', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    Environment::factory()->for($site)->create(['type' => 'preview', 'slug' => 'pr-7', 'name' => 'pr-7']);

    foreach ([route('sites.radar', ['acme', 'env' => 'pr-7']), route('environments.show', ['acme', 'pr-7'])] as $page) {
        $this->actingAs($user)->get($page)->assertOk()
            ->assertSee('href="' . route('sites.backups', ['acme', 'env' => 'pr-7']) . '"', false)
            ->assertSee('href="' . route('deployments.index', ['acme', 'env' => 'pr-7']) . '"', false)
            ->assertSee('href="' . route('sites.show', 'acme') . '"', false);
    }
});

test('the command search reaches environments, and settings only for people who can change them', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    Environment::factory()->for($site)->create(['type' => 'preview', 'slug' => 'pr-7', 'name' => 'pr-7']);
    $this->actingAs($user);
    request()->setUserResolver(fn () => $user);

    $labels = array_column(app(App\Services\AppNavigation::class)->siteShortcuts($site), 'label');
    expect($labels)->toContain('Preview: pr-7')->toContain('Variables and secrets');

    request()->setUserResolver(fn () => User::factory()->create());
    expect(array_column(app(App\Services\AppNavigation::class)->siteShortcuts($site), 'group'))->not->toContain('Settings');
});

test('the latest deployment on the site overview is always one of Production', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $test = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop']);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_message' => 'Live change', 'status' => 'success', 'trigger' => 'manual', 'steps' => []]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $test->id, 'branch' => 'develop', 'commit_message' => 'Try something', 'status' => 'failed', 'trigger' => 'auto', 'steps' => []]);

    expect(app(SiteOverview::class)->latestDeployment($site))->toMatchArray(['title' => 'Live change', 'environment' => 'Production']);
});
