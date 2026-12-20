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
        ->assertSee('This deployment failed')
        ->assertSee('Error: configuration import failed')
        ->assertSee('data-lifna-copy="deployment-log"', false)
        ->assertSee('href="' . route('deployments.log', [$site->slug, $deployment->id]) . '"', false)
        ->assertSee('data-copy-link="' . route('deployments.show', [$site->slug, $deployment->id]) . '"', false)
        ->assertSee('Config import');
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
    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))->assertOk()->assertSee('No log yet');
});

test('a deployment cannot be opened or downloaded through another site', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create();
    $other = Site::factory()->for($user)->create();
    $deployment = loggedDeployment($other);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))->assertNotFound();
    $this->actingAs($user)->get(route('deployments.log', [$site->slug, $deployment->id]))->assertNotFound();
});
