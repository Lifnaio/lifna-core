<?php

use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\SiteStatusSummary;

function siteStatus(Site $site): array
{
    return collect(app(SiteStatusSummary::class)->for($site->fresh()))->keyBy('name')->all();
}

test('a new site reports what has not happened yet without calling it a problem', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);

    $status = siteStatus($site);

    // Drupal has not been installed and nothing has deployed, so the site is not called live.
    expect($status['Site'])->toMatchArray(['status' => 'warning', 'state' => 'Setup not finished'])
        ->and($status['Last deployment']['state'])->toBe('None yet')
        ->and($status['Backups'])->toMatchArray(['status' => 'neutral', 'state' => 'After the first deploy'])
        ->and($status['Security'])->toMatchArray(['status' => 'neutral', 'state' => 'After the first deploy'])
        ->and($status['Domains']['state'])->toBe('Lifna address only')
        ->and($status['Monitoring']['status'])->not->toBe('danger');
});

test('an installed site that has never deployed is not live yet', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'b1',
        'commit_message' => 'First', 'status' => 'running', 'trigger' => 'manual', 'steps' => [],
    ]);

    expect(siteStatus($site)['Site'])->toMatchArray(['state' => 'Not live yet', 'status' => 'neutral']);
});

test('a failed production deployment needs attention and links to its log', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $deployment = Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'a41c9e2f0b11',
        'commit_message' => 'Update opening hours', 'status' => 'failed', 'trigger' => 'manual', 'steps' => [],
    ]);

    $item = siteStatus($site)['First deployment'];

    expect($item['status'])->toBe('danger')
        ->and($item['href'])->toBe(route('deployments.show', [$site->slug, $deployment->id]));

    Deployment::forceCreate([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'c0ffee',
        'commit_message' => 'Earlier', 'status' => 'success', 'trigger' => 'manual', 'steps' => [],
        'created_at' => now()->subDay(), 'finished_at' => now()->subDay(),
    ]);

    // Once a version has gone live, a failure is the latest deployment, not the first.
    expect(siteStatus($site)['Last deployment']['status'])->toBe('danger');
});

test('backups older than a day and a half are out of date', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $backup = Backup::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'automated', 'status' => 'complete', 'storage_disk' => 'local']);
    $backup->forceFill(['created_at' => now()->subDays(3)])->save();

    expect(siteStatus($site)['Backups']['status'])->toBe('warning');

    $backup->forceFill(['created_at' => now()->subHours(5)])->save();

    expect(siteStatus($site)['Backups'])->toMatchArray(['status' => 'success', 'state' => 'Up to date']);
});

test('a domain waiting for DNS is named and links to the domain settings', function (): void {
    $site = Site::factory()->for(User::factory())->create(['slug' => 'jane']);
    SiteDomain::factory()->for($site)->create(['domain' => 'example.com', 'verified' => true, 'is_primary' => true]);
    SiteDomain::factory()->for($site)->create(['domain' => 'www.example.com', 'verified' => false, 'is_primary' => false]);

    // Someone who can only look at the site gets no link to a page they can't open.
    expect(siteStatus($site)['Domains']['href'])->toBeNull();

    $this->actingAs($site->user);
    $item = siteStatus($site)['Domains'];

    expect($item['state'])->toBe('1 of 2 connected')
        ->and($item['status'])->toBe('warning')
        ->and($item['note'])->toBe('www.example.com is waiting for its DNS record.')
        ->and($item['href'])->toBe(route('sites.domains', 'jane'));
});

test('a healthy site says so in one line, and lists its checks once', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'health_ok' => true, 'last_health_check_at' => now(), 'drupal_installed_at' => now()->subWeek()]);
    Deployment::create(['site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'status' => 'success', 'trigger' => 'manual', 'steps' => [], 'finished_at' => now()->subHour()]);

    $this->actingAs($user)->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Nothing needs your attention.')
        ->assertSee('data-site-checks', false)
        ->assertDontSee('data-site-need=', false);
});

test('security is green only after a scan ran and passed', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'b1',
        'commit_message' => 'First', 'status' => 'success', 'trigger' => 'manual', 'steps' => [],
    ]);

    expect(siteStatus($site)['Security'])->toMatchArray(['status' => 'neutral', 'state' => 'Not scanned yet']);

    App\Models\SecurityAudit::create(['site_id' => $site->id, 'status' => 'running', 'started_at' => now()]);
    expect(siteStatus($site)['Security']['state'])->toBe('Not scanned yet');

    App\Models\SecurityAudit::create(['site_id' => $site->id, 'status' => 'failed', 'failure' => 'timeout', 'started_at' => now(), 'completed_at' => now()]);
    expect(siteStatus($site)['Security'])->toMatchArray(['status' => 'warning', 'state' => 'Last scan failed']);

    App\Models\SecurityAudit::create(['site_id' => $site->id, 'status' => 'secure', 'started_at' => now(), 'completed_at' => now()->addMinute()]);
    expect(siteStatus($site)['Security'])->toMatchArray(['status' => 'success', 'state' => 'No updates waiting']);
});

test('connected domains are not called healthy while nothing is live behind them', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()]);
    SiteDomain::factory()->for($site)->create(['domain' => 'example.com', 'verified' => true, 'is_primary' => true]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'f1',
        'commit_message' => 'First', 'status' => 'failed', 'trigger' => 'manual', 'steps' => [],
    ]);

    expect(siteStatus($site)['Domains'])->toMatchArray(['status' => 'neutral', 'state' => '1 of 1 connected', 'detail' => 'Site not live yet']);
});

test('the backups fact links to the site backups page for production', function (): void {
    $site = Site::factory()->for(User::factory())->create(['slug' => 'jane']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    Backup::create(['site_id' => $site->id, 'environment_id' => $production->id, 'type' => 'automated', 'status' => 'failed', 'storage_disk' => 'local']);

    expect(siteStatus($site)['Backups']['href'])->toBe(route('sites.backups', ['jane', 'env' => 'main']));
});

test('an old health check is not reported as working', function (): void {
    $site = Site::factory()->for(User::factory())->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now(), 'health_ok' => true, 'last_health_check_at' => now()->subHours(3)]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'ok1',
        'commit_message' => 'Live', 'status' => 'success', 'trigger' => 'manual', 'steps' => [],
    ]);

    expect(siteStatus($site)['Site'])->toMatchArray(['status' => 'warning', 'state' => 'No recent check']);

    $production->forceFill(['last_health_check_at' => now()->subMinutes(4)])->save();

    expect(siteStatus($site)['Site'])->toMatchArray(['status' => 'success', 'state' => 'Working']);
});
