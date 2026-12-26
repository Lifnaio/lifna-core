<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\DeploymentService;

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

test('a push that a newer release replaced says so and links to the deploy that ran', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'deploy_mode' => 'manual']);
    $deployments = app(DeploymentService::class);
    $older = $deployments->deploy($site, $env, 'main', null, 'auto', commitHash: '3ac5cf6aaaa', commitMessage: 'Older push');
    $newer = $deployments->deploy($site, $env, 'main', null, 'auto', commitHash: '1a3a554bbbb', commitMessage: 'Newer push');
    $deployments->flushQueue($env, $user);

    expect($older->refresh()->replacedById())->toBe($newer->id)
        ->and($newer->refresh()->replacedById())->toBeNull();

    $this->actingAs($user)->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSeeInOrder(['Older push', 'Replaced', '1a3a554', 'Did not run'])
        ->assertDontSee('Cancelled');
    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $older->id]))
        ->assertOk()
        ->assertSee('Replaced by 1a3a554')
        ->assertSee('never ran')
        ->assertSee(route('deployments.show', [$site->slug, $newer->id]));
});

test('a deploy someone cancelled is not called replaced', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $deployment = loggedDeployment($site, ['status' => 'cancelled', 'log' => 'Cancelled by user.']);

    $this->actingAs($user)->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee('Cancelled')
        ->assertDontSee('Replaced');
    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertSee('Cancelled')
        ->assertDontSee('data-deploy-replaced', false);
});

function liveDeploy(Site $site): array
{
    $deployment = loggedDeployment($site, ['status' => 'pending', 'steps' => [], 'log' => 'Creating pre-deploy backup...', 'started_at' => now()]);
    $action = app(ActionRecorder::class)->start('deploy', $site, $deployment->environment, null, 'Deploy');
    $action->update(['metadata' => ['deployment_id' => $deployment->id]]);
    $action->startStep('backup', 10, 'Creating pre-deployment backup...');
    $action->completeStep('backup');
    $action->startStep('updb', 60, 'Applying database updates...');

    return [$deployment, $action->refresh()];
}

test('a running deploy shows its live steps in the list and on its own page', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    [$deployment, $action] = liveDeploy($site);
    $poll = 'data-poll-url="' . route('actions.json', [$site->slug, $action->id]) . '"';

    $this->actingAs($user)->get(route('deployments.index', $site->slug))
        ->assertOk()
        ->assertSee($poll, false)
        ->assertSeeInOrder(['Creating pre-deployment backup', 'Importing configuration', 'data-live-step-for="' . $action->id . '"', 'Step 4 of 7: Applying database updates'], false);
    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertSee($poll, false)
        ->assertSee('Applying database updates')
        ->assertSee('data-action-steps="' . $action->id . '"', false)
        ->assertDontSee('data-operation-log', false);
    $this->actingAs($user)->getJson(route('actions.json', [$site->slug, $action->id]))
        ->assertJson(['step_line' => 'Step 4 of 7: Applying database updates'])
        ->assertJsonPath('steps_html', fn (string $html): bool => str_contains($html, 'data-action-steps="' . $action->id . '"') && str_contains($html, 'aria-current="step"'));
});

test('a deploy that failed shows how far it got even though it recorded no steps', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    [$deployment, $action] = liveDeploy($site);
    $action->fail('drush updb failed');
    $deployment->update(['status' => 'failed']);

    $this->actingAs($user)->get(route('deployments.show', [$site->slug, $deployment->id]))
        ->assertOk()
        ->assertDontSee('data-live-action ', false)
        ->assertSeeInOrder(['Done: </span>Creating pre-deployment backup', 'Failed: </span>Applying database updates', 'Not started: </span>Importing configuration'], false);
});
