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

    expect($status['Site']['status'])->toBe('success')
        ->and($status['Last deployment']['state'])->toBe('None yet')
        ->and($status['Backups']['status'])->toBe('pending')
        ->and($status['Security']['status'])->toBe('success')
        ->and($status)->not->toHaveKey('Domains');
});

test('a failed production deployment needs attention and links to its log', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main']);
    $deployment = Deployment::create([
        'site_id' => $site->id, 'environment_id' => $production->id, 'branch' => 'main', 'commit_hash' => 'a41c9e2f0b11',
        'commit_message' => 'Update opening hours', 'status' => 'failed', 'trigger' => 'manual', 'steps' => [],
    ]);

    $item = siteStatus($site)['Last deployment'];

    expect($item['status'])->toBe('danger')
        ->and($item['href'])->toBe(route('deployments.show', [$site->slug, $deployment->id]));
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

    $item = siteStatus($site)['Domains'];

    expect($item['state'])->toBe('1 of 2 connected')
        ->and($item['status'])->toBe('warning')
        ->and($item['note'])->toBe('www.example.com is waiting for its DNS record.')
        ->and($item['href'])->toBe(route('sites.settings', 'jane') . '#domains');
});

test('the site overview shows the site status list', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('data-site-status', false)
        ->assertSee('Site status');
});
