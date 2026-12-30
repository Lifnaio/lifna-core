<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function listedSite(User $user, string $name, array $attributes = [], string $deploy = 'success'): Site
{
    $site = Site::factory()->for($user)->create(['name' => $name, 'slug' => str($name)->slug(), 'status' => 'active', ...$attributes]);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'health_ok' => true, 'last_health_check_at' => now(), 'drupal_installed_at' => now()]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'status' => $deploy, 'trigger' => 'manual', 'steps' => [], 'finished_at' => now()]);

    return $site;
}

test('the sites list opens as a grid for a few sites, and as a list on request', function (): void {
    $user = User::factory()->create();
    listedSite($user, 'Acme');
    listedSite($user, 'Atlas');

    $this->actingAs($user)->get(route('sites.index'))->assertOk()->assertSee('data-site-card="acme"', false);
    $this->actingAs($user)->get(route('sites.index', ['view' => 'list']))->assertOk()
        ->assertSee('<tr id="site-card-', false)
        ->assertSee('Acme');
});

test('the sites list sorts by what needs attention, by name and by newest', function (): void {
    $user = User::factory()->create();
    listedSite($user, 'Acme', ['created_at' => now()->subDays(3)]);
    listedSite($user, 'Zephyr', ['created_at' => now()->subDays(2)], 'failed');
    listedSite($user, 'Meadow', ['created_at' => now()->subDay()]);
    $order = fn (?string $sort): array => (function () use ($user, $sort): array {
        preg_match_all('/data-site-card="([\w-]+)"/', (string) $this->actingAs($user)->get(route('sites.index', array_filter(['sort' => $sort])))->assertOk()->getContent(), $found);

        return $found[1];
    })->call($this);

    expect($order(null)[0])->toBe('zephyr')
        ->and($order('name'))->toBe(['acme', 'meadow', 'zephyr'])
        ->and($order('newest'))->toBe(['meadow', 'zephyr', 'acme']);
});

test('unknown filters in the address fall back to the defaults', function (): void {
    $user = User::factory()->create();
    listedSite($user, 'Acme');

    $this->actingAs($user)->get(route('sites.index', ['show' => 'nonsense', 'sort' => 'nonsense', 'view' => 'nonsense']))
        ->assertOk()->assertSee('data-site-card="acme"', false);
});

test('more sites do not mean more queries on the sites page', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $count = function () use ($user): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($user)->get(route('sites.index'))->assertOk();

        return count(DB::getQueryLog());
    };
    foreach (range(1, 3) as $n) {
        listedSite($user, "Atlas {$n}", ['server_id' => $server->id]);
    }
    $count();
    $few = $count();
    foreach (range(4, 8) as $n) {
        listedSite($user, "Atlas {$n}", ['server_id' => $server->id]);
    }

    expect($count())->toBeLessThanOrEqual($few + 1);
});
