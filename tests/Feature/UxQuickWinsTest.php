<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;

test('new test and preview environments deploy on push while production waits for approval', function (): void {
    $site = Site::factory()->create();

    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $develop = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'develop']);
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'pr-1']);
    $pinned = Environment::factory()->create(['site_id' => $site->id, 'type' => 'development', 'slug' => 'qa', 'deploy_mode' => 'manual']);

    expect($production->fresh()->deploy_mode)->toBe('manual')
        ->and($develop->fresh()->deploy_mode)->toBe('auto')
        ->and($preview->fresh()->deploy_mode)->toBe('auto')
        ->and($pinned->fresh()->deploy_mode)->toBe('manual');
});

test('a dedicated site without a server gets a plain-English error', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Acme Shop', 'slug' => 'acme-shop', 'type' => 'new', 'hosting' => 'dedicated',
    ])->assertSessionHasErrors(['server_id' => 'Pick one of your servers for this site, or order one first.']);
});

test('servers that cannot take a new site say why', function (): void {
    $ordered = Server::factory()->make(['status' => 'pending', 'user_id' => 1, 'provider' => 'hetzner', 'ordered_at' => now(), 'provider_server_id' => null]);
    $creating = Server::factory()->make(['status' => 'pending', 'provider' => 'hetzner', 'provider_server_id' => '42']);
    $oldAgent = Server::factory()->make(['status' => 'active', 'provider' => 'hetzner', 'capabilities' => []]);
    $ready = Server::factory()->make(['status' => 'active', 'provider' => 'hetzner', 'capabilities' => ['environment.ensure@1']]);

    expect($ordered->newSiteBlocker())->toContain('confirming your order')
        ->and($creating->newSiteBlocker())->toContain('Being set up')
        ->and($oldAgent->newSiteBlocker())->toContain('Updating its Pod agent')
        ->and($ready->newSiteBlocker())->toBeNull();
});

test('server usage leaves out figures the agent has not reported', function (): void {
    expect(Server::factory()->make(['capacity' => ['cpu_cores' => 4]])->usageSummary())->toBeNull()
        ->and(Server::factory()->make(['capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40]])->usageSummary())->toBe('Memory 40%')
        ->and(Server::factory()->make(['capacity' => [
            'memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 200, 'disk_used_bytes' => 50,
        ]])->usageSummary())->toBe('Memory 40% · Disk 25%');
});

test('a brand-new account is welcomed rather than welcomed back', function (): void {
    $user = User::factory()->create(['name' => 'Sam Newcustomer']);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Welcome, Sam')->assertDontSee('Welcome back');

    Site::factory()->create(['user_id' => $user->id]);
    $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Welcome back, Sam');
});

function uxAdmin(): User
{
    Spatie\Permission\Models\Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

test('the admin server pages list every missing Pod setting up front', function (): void {
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'http://not-https.test',
        'lifna.pod.job_signing_key' => null,
        'lifna.pod.agent_version' => 'v0.1.0',
        'lifna.pod.agent_release_url' => 'https://releases.lifna.test',
    ]);
    Illuminate\Support\Facades\Http::fake(['releases.lifna.test/*' => Illuminate\Support\Facades\Http::response('', 404)]);
    $admin = uxAdmin();

    foreach ([route('admin.servers'), route('admin.servers.create')] as $url) {
        $this->actingAs($admin)->get($url)->assertOk()
            ->assertSee('Fix these settings before adding a Pod or approving an order')
            ->assertSee('must be an https URL')
            ->assertSee('Set LIFNA_POD_JOB_SIGNING_KEY')
            ->assertSee('has no release to install');
    }
});

test('admins are told when a dedicated server order is waiting', function (): void {
    config(['lifna.pod.enabled' => true]);
    $admin = uxAdmin();

    $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->assertDontSee('waiting for approval');

    Server::factory()->create(['status' => 'pending', 'provider' => 'hetzner', 'user_id' => User::factory()->create()->id, 'ordered_at' => now(), 'provider_server_id' => null]);

    $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('1 dedicated server order waiting for approval')
        ->assertSee('1 server order to approve');
});

test('ordering a server from the new-site form keeps what was typed', function (): void {
    config(['lifna.pod.enabled' => true]);

    $this->actingAs(User::factory()->create())->get(route('sites.create', ['hosting' => 'dedicated']))->assertOk()
        ->assertSee('data-save-site-draft', false)
        ->assertSee('lifna.newSiteDraft', false);
});
