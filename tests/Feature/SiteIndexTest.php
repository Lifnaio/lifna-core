<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteVisitorDay;
use App\Models\UsageRecord;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

test('admin sites index shows every site with owner details in a table', function (): void {
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $firstOwner = User::factory()->create(['name' => 'First Owner', 'email' => 'first-owner@example.com']);
    $secondOwner = User::factory()->create(['name' => 'Second Owner', 'email' => 'second-owner@example.com']);

    Site::factory()->create([
        'user_id' => $firstOwner->id,
        'name' => 'First Customer Site',
        'slug' => 'first-customer-site',
    ]);
    Site::factory()->create([
        'user_id' => $secondOwner->id,
        'name' => 'Second Customer Site',
        'slug' => 'second-customer-site',
    ]);

    $this->actingAs($admin)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('System-wide Drupal sites and account ownership.')
        ->assertSee('<th class="px-5 py-3 text-left text-xs text-fg-muted">User</th>', false)
        ->assertDontSee('>Agency</th>', false)
        ->assertSee('First Customer Site')
        ->assertSee('first-owner@example.com')
        ->assertSee('Second Customer Site')
        ->assertSee('second-owner@example.com');
});

test('customer sites index only shows their own sites', function (): void {
    $user = User::factory()->create();
    $otherUser = User::factory()->create(['email' => 'other-owner@example.com']);

    Site::factory()->create([
        'user_id' => $user->id,
        'name' => 'Owned Site',
        'slug' => 'owned-site',
    ]);
    Site::factory()->create([
        'user_id' => $otherUser->id,
        'name' => 'Hidden Site',
        'slug' => 'hidden-site',
    ]);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('Every site in your personal space.')
        ->assertSee('Owned Site')
        ->assertDontSee('Hidden Site')
        ->assertDontSee('other-owner@example.com');
});

test('a customer with no sites is welcomed with the new site and migrate routes', function (): void {
    $user = User::factory()->create(['name' => 'Sam Rivers']);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-first-visit', false)
        ->assertSee("Welcome, Sam. Let's get your first site running.")
        ->assertSee('Start a new site')
        ->assertSee(route('sites.create'), false)
        ->assertSee('Migrate a site')
        ->assertSee(route('sites.migrate'), false)
        ->assertDontSee('Every site in');
});

test('a customer with sites does not see the first visit welcome', function (): void {
    $user = User::factory()->create();
    Site::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)
        ->get(route('sites.index'))
        ->assertOk()
        ->assertDontSee('data-first-visit', false);
});

test('a site whose newest production deployment failed counts as needing you and is listed first', function (): void {
    $user = User::factory()->create();
    $healthy = Site::factory()->for($user)->create(['status' => 'active', 'name' => 'Healthy site']);
    $broken = Site::factory()->for($user)->create(['status' => 'active', 'name' => 'Broken site']);
    $production = Environment::factory()->for($broken)->create(['type' => 'production', 'slug' => 'main']);
    Deployment::create(['site_id' => $broken->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'abc1234', 'trigger' => 'manual', 'steps' => [], 'status' => 'failed']);

    $this->actingAs($user)->get(route('sites.index'))->assertOk()
        ->assertSee('1 needs you')
        ->assertSeeInOrder(['data-site-card="' . $broken->slug . '"', 'data-site-card="' . $healthy->slug . '"'], false);
});

test('the admin list shows the servers each site is on and the same visitors as the usage page', function (): void {
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    [$live, $previews] = array_map(fn (string $name): Server => Server::factory()->create(['name' => $name, 'slug' => $name, 'user_id' => $admin->id]), ['live-1', 'previews-1']);
    $site = Site::factory()->for($admin)->create(['slug' => 'kite-pottery', 'billing_status' => 'server']);
    Environment::factory()->for($site)->create(['type' => 'staging', 'slug' => 'staging', 'server_id' => $previews->id]);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'server_id' => $live->id]);
    UsageRecord::create(['site_id' => $site->id, 'period' => now()->format('Y-m'), 'visits' => 50037, 'unique_visitors' => 9, 'recorded_at' => now()]);
    SiteVisitorDay::create(['site_id' => $site->id, 'date' => now()->toDateString(), 'unique_visitors' => 2267, 'page_views' => 4000]);

    $host = (string) parse_url((string) $site->main_url, PHP_URL_HOST);
    $this->actingAs($admin)->get(route('sites.index'))->assertOk()
        ->assertSeeInOrder([$host, 'live-1', 'Also on previews-1', '2,267'])
        ->assertDontSee('server plan')->assertDontSee('50,037');
    $this->get(route('workspace.usage'))->assertSeeInOrder([$host, 'live-1', 'Also on previews-1', '2,267']);
});

test('a customer is not told the name of a server Lifna shares between accounts', function (): void {
    $user = User::factory()->create();
    $shared = Server::factory()->create(['name' => 'pool-7', 'slug' => 'pool-7', 'user_id' => null, 'agency_id' => null]);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active']);
    Environment::factory()->for($site)->create(['server_id' => $shared->id]);

    $this->actingAs($user)->get(route('workspace.usage'))->assertOk()->assertSee('Lifna-managed')->assertDontSee('pool-7');
});
