<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteCardSummary;

function siteCard(Site $site): array
{
    return app(SiteCardSummary::class)->for($site->fresh());
}

function cardDeployment(Site $site, Environment $environment, array $attributes): Deployment
{
    return Deployment::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'branch' => 'main',
        'commit_hash' => 'a41c9e2f0b11',
        'commit_message' => 'Update opening hours',
        'trigger' => 'manual',
        'steps' => [],
        ...$attributes,
    ]);
}

test('a healthy shared site has no attention panel and no server figures', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active', 'hosting' => 'shared']);

    $card = siteCard($site);

    expect($card['hosting'])->toBe('Lifna’s server')
        ->and($card['health'])->toBe(['tone' => 'success', 'label' => 'Active'])
        ->and($card['deploy']['label'])->toBe('No deployments yet')
        ->and($card['needs'])->toBe([])
        ->and($card['server'])->toBeNull();
});

test('health, the last deployment and what needs you are reported separately', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()->subWeek()]);
    cardDeployment($site, $production, ['status' => 'success', 'finished_at' => now()->subDay()])->forceFill(['created_at' => now()->subDay()])->save();
    $deployment = cardDeployment($site, $production, ['status' => 'failed', 'finished_at' => now()->subHour()]);

    $card = siteCard($site);

    expect($card['health']['label'])->toBe('Active')
        ->and($card['deploy']['tone'])->toBe('danger')
        ->and($card['deploy']['label'])->toBe('Deployment failed')
        ->and($card['needs'])->toHaveCount(1)
        ->and($card['needs'][0]['key'])->toBe('deploy-failed')
        ->and($card['needs'][0]['href'])->toBe(route('deployments.show', [$site->slug, $deployment->id]));
});

test('a running deployment shows as building without asking for attention', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    cardDeployment($site, $production, ['status' => 'running', 'started_at' => now()->subMinute()]);

    $card = siteCard($site);

    expect($card['deploy']['label'])->toBe('Building now')->and($card['needs'])->toBe([]);
});

test('a dedicated site labels its usage as the whole server\'s figures', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->create([
        'user_id' => $user->id,
        'name' => 'fernhill-01',
        'capacity' => ['memory_bytes' => 1000, 'memory_used_bytes' => 610, 'disk_bytes' => 1000, 'disk_used_bytes' => 480],
    ]);
    $site = Site::factory()->for($user)->create(['name' => 'Fernhill Dental', 'slug' => 'fernhill-dental', 'hosting' => 'dedicated', 'server_id' => $server->id]);

    expect(siteCard($site)['server'])->toBe(['name' => 'fernhill-01', 'meters' => ['Memory' => 61, 'Disk' => 48]]);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-server', false)
        ->assertSee('figures for the whole server')
        ->assertSee('Your server');
});

test('a trial site says how many days are left', function (): void {
    $site = Site::factory()->for(User::factory())->create(['billing_status' => 'free', 'trial_ends_at' => now()->addDays(12)->addHour()]);

    expect(siteCard($site)['plan'])->toBe('Per-site trial, 13 days left');
});

test('the sites list card opens the site and keeps its actions reachable', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['name' => 'Jane', 'slug' => 'jane', 'status' => 'failed']);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-card', false)
        ->assertSee('Jane<span', false)
        ->assertSee('open site overview')
        ->assertSee('data-site-setup-failed', false)
        ->assertSee('aria-label="See what failed for Jane"', false);
});

test('the sites list can be searched and narrowed to the sites that need you', function (): void {
    $user = User::factory()->create();
    $zebra = Site::factory()->for($user)->create(['name' => 'Zebra Crossing', 'slug' => 'zebra', 'status' => 'active', 'hosting' => 'shared']);
    $apple = Site::factory()->for($user)->create(['name' => 'Apple Orchard', 'slug' => 'apple', 'status' => 'failed', 'hosting' => 'shared']);
    $mango = Site::factory()->for($user)->create(['name' => 'Mango Grove', 'slug' => 'mango', 'status' => 'active', 'hosting' => 'dedicated']);
    // The header switcher lists every site, so look for the cards themselves.
    $card = fn (Site $site): string => 'id="site-card-' . $site->id . '"';

    $this->actingAs($user)->get(route('sites.index', ['q' => 'zeb']))
        ->assertOk()
        ->assertSee('data-site-filters', false)
        ->assertSee($card($zebra), false)
        ->assertDontSee($card($apple), false);

    $this->actingAs($user)->get(route('sites.index', ['show' => 'attention']))
        ->assertOk()
        ->assertSee($card($apple), false)
        ->assertDontSee($card($zebra), false);

    // Sites that need someone always come first; old links that asked for another order still open the list.
    $this->actingAs($user)->get(route('sites.index', ['sort' => 'name', 'show' => 'dedicated']))
        ->assertOk()
        ->assertSeeInOrder([$card($apple), $card($zebra)], false)
        ->assertSee($card($mango), false);

    $this->actingAs($user)->get(route('sites.index', ['q' => 'nothing-like-this']))
        ->assertOk()
        ->assertSee('No sites match')
        ->assertSee('Clear filters');
});

test('a percent sign in the site search is matched literally', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['name' => 'Saltmarsh Arts', 'slug' => 'saltmarsh']);

    $this->actingAs($user)->get(route('sites.index', ['q' => '%']))->assertOk()->assertSee('No sites match');
});

test('a longer sites list switches between all sites and those that need you, and keeps the search', function (): void {
    $user = User::factory()->create();
    foreach (range(1, 6) as $number) {
        Site::factory()->for($user)->create(['name' => "Atlas {$number}", 'slug' => "atlas-{$number}", 'status' => 'failed']);
    }
    Site::factory()->for($user)->create(['name' => 'Acme', 'slug' => 'acme', 'status' => 'failed']);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-show', false)
        ->assertSeeText('All sites 7')
        ->assertSeeText('Needs you 7')
        ->assertDontSee('<select id="site-', false);

    $this->actingAs($user)->get(route('sites.index', ['q' => 'acme', 'show' => 'attention']))
        ->assertOk()
        ->assertSeeText('All sites 1')
        ->assertSeeText('Needs you 1')
        ->assertSee('<input type="hidden" name="show" value="attention">', false)
        ->assertSee('href="' . route('sites.index', ['q' => 'acme']) . '"', false)
        ->assertSee('href="' . route('sites.index', ['show' => 'attention']) . '"', false);
});

test('a short sites list shows a count line and no search, as designed', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['name' => 'Calm Site', 'status' => 'active']);
    Site::factory()->for($user)->create(['name' => 'Broken Site', 'status' => 'failed']);

    $this->actingAs($user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-count', false)
        ->assertSeeText('2 sites · 1 needs you')
        ->assertSeeText('Sites that need you are listed first.')
        ->assertDontSee('data-site-filters', false);
});

test('a live site says Working only after its health check answered, and Not responding when it did not', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'health_ok' => true, 'last_health_check_at' => now(), 'drupal_installed_at' => now()->subWeek()]);

    expect(siteCard($site)['health'])->toBe(['tone' => 'success', 'label' => 'Working']);

    $production->update(['health_ok' => false, 'health_message' => 'Timed out after 10 seconds']);
    expect(siteCard($site)['health'])->toBe(['tone' => 'danger', 'label' => 'Not responding']);

    $this->actingAs($site->user)->get(route('sites.show', $site->slug))->assertOk()->assertSee('Not responding')->assertSee('Timed out after 10 seconds');
});

test('a site that never went live says so, names a failed first deployment and offers the installer', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'last_health_check_at' => null, 'drupal_installed_at' => null]);

    $card = siteCard($site);
    expect($card['health'])->toBe(['tone' => 'warning', 'label' => 'Setup not finished'])
        ->and(collect($card['needs'])->pluck('key')->all())->toContain('installer');

    cardDeployment($site, $production, ['status' => 'failed', 'finished_at' => now()->subMinutes(35)]);
    $card = siteCard($site);
    expect($card['health'])->toBe(['tone' => 'neutral', 'label' => 'Not live yet'])
        ->and($card['deploy']['label'])->toBe('First deployment failed')
        ->and($card['needs'][0]['action'])->toBe('See what failed');

    cardDeployment($site, $production, ['status' => 'success', 'finished_at' => now()->subMinutes(20)])->forceFill(['created_at' => now()->subMinutes(21)])->save();
    cardDeployment($site, $production, ['status' => 'failed', 'finished_at' => now()->subMinutes(5)])->forceFill(['created_at' => now()->addSecond()])->save();
    expect(siteCard($site)['deploy']['label'])->toBe('Deployment failed');
});
