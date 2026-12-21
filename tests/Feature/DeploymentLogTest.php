<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

function loggedDeployment(Site $site, array $attributes = []): Deployment
{
    $environment = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'main']);

    return Deployment::create([
        'site_id' => $site->id,
        'environment_id' => $environment->id,
        'branch' => 'main',
        'commit_hash' => 'a41c9e2f0b11',
        'commit_message' => 'Update opening hours',
        'status' => 'failed',
        'trigger' => 'manual',
        'steps' => [['step' => 'config_import', 'status' => 'failed']],
        'log' => "drush cim -y\nError: configuration import failed",
        ...$attributes,
    ]);
}

test('the deployment page shows the log with copy, download and share actions', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $deployment = loggedDeployment($site);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertSee('Update opening hours')
        ->assertSee('Import configuration stopped')
        ->assertSee('Error: configuration import failed')
        ->assertSee('<button type="button" data-log-copy', false)
        ->assertSee('bg-terminal', false)
        ->assertSee('data-log-first-error', false)
        ->assertSee('href="' . route('deployments.log', [$site->slug, $deployment->id]) . '"', false)
        ->assertSee('data-copy-link="' . route('deployments.show', [$site->slug, $deployment->id]) . '"', false)
        ->assertSee('Import configuration');
});

test('a deployment without recorded steps gives the log the full width instead of an empty Steps panel', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $deployment = loggedDeployment($site, ['steps' => null]);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertDontSee('did not record its steps')
        ->assertDontSee('lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]', false)
        ->assertSee('Error: configuration import failed');
});

test('the deployment log downloads as a text file', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $deployment = loggedDeployment($site);

    $response = $this->actingAs($user)->get(route('deployments.log', [$site->slug, $deployment->id]))->assertOk();

    expect($response->headers->get('content-disposition'))->toContain("jane-deployment-{$deployment->id}.log")
        ->and($response->streamedContent())->toBe("drush cim -y\nError: configuration import failed");
});

test('a deployment with no log has nothing to download', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $deployment = loggedDeployment($site, ['log' => null, 'status' => 'queued']);

    $this->actingAs($user)->get(route('deployments.log', [$site->slug, $deployment->id]))->assertNotFound();
    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))->assertOk()->assertSee('The log starts once this deploy is released.');
});

test('a deployment cannot be opened or downloaded through another site', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $other = Site::factory()->for($user)->create();
    $deployment = loggedDeployment($other);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))->assertNotFound();
    $this->actingAs($user)->get(route('deployments.log', [$site->slug, $deployment->id]))->assertNotFound();
});

test('the deployments list can be narrowed to one environment', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    loggedDeployment($site, ['commit_message' => 'Live change']);
    $test = Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop']);
    Deployment::create([
        'site_id' => $site->id,
        'environment_id' => $test->id,
        'branch' => 'develop',
        'commit_hash' => 'b52d0f3a1c22',
        'commit_message' => 'Test change',
        'status' => 'success',
        'trigger' => 'manual',
    ]);

    // Like every page with the environment picker, the list opens on Production.
    $this->actingAs($user)->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee('All environments')
        ->assertViewHas('deployments', fn ($deployments): bool => $deployments->total() === 1 && $deployments->first()->commit_message === 'Live change');

    $this->actingAs($user)->get(route('deployments.index', [$site->slug, 'env' => 'all']))
        ->assertOk()
        ->assertViewHas('deployments', fn ($deployments): bool => $deployments->total() === 2);

    $this->actingAs($user)->get(route('deployments.index', [$site->slug, 'env' => 'develop']))
        ->assertOk()
        ->assertViewHas('deployments', fn ($deployments): bool => $deployments->total() === 1 && $deployments->first()->branch === 'develop');
});
