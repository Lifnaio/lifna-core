<?php

declare(strict_types=1);

use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

/** @param  array<string, mixed>  $attributes */
function stateDeployment(array $attributes, string $environment = 'production'): Deployment
{
    $site = Site::factory()->for(User::factory()->create(['name' => 'Ava Morgan']))->create();
    $env = Environment::factory()->for($site)->create(['type' => $environment, 'slug' => 'main', 'branch' => 'main']);

    return Deployment::create($attributes + ['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'trigger' => 'manual', 'triggered_by' => $site->user_id, 'steps' => []])->fresh();
}

test('every deployment state has one name', function (array $attributes, string $label): void {
    expect(stateDeployment($attributes)->state()['label'])->toBe($label);
})->with([
    'waiting for release' => [['status' => 'queued'], 'Waiting for release'],
    'queued' => [['status' => 'pending'], 'Queued'],
    'deploying' => [['status' => 'running'], 'Deploying'],
    'succeeded' => [['status' => 'success'], 'Succeeded'],
    'failed' => [['status' => 'failed'], 'Failed'],
    'rolled back' => [['status' => 'failed', 'log' => 'Rolling code back to commit abc123 because deploy failed before Drupal maintenance.'], 'Failed, rolled back'],
    'rollback failed' => [['status' => 'failed', 'log' => "Rolling code back to commit abc123.\nCode rollback failed: locked"], 'Failed'],
    'cancelled' => [['status' => 'cancelled'], 'Cancelled'],
    'replaced' => [['status' => 'cancelled', 'log' => 'Superseded by deployment #12'], 'Replaced'],
]);

test('a running deployment says when it is building', function (): void {
    $deployment = stateDeployment(['status' => 'running']);
    $action = new Action(['steps' => [['key' => 'build', 'label' => 'Build', 'status' => 'running']]]);

    expect($deployment->state($action)['label'])->toBe('Building');
});

test('only a deployment that ran was released by someone', function (): void {
    expect(stateDeployment(['status' => 'queued'])->startedBy())->toBe('Queued by Ava Morgan')
        ->and(stateDeployment(['status' => 'queued', 'trigger' => 'auto', 'triggered_by' => null])->startedBy())->toBe('Push to main')
        ->and(stateDeployment(['status' => 'queued', 'trigger' => 'auto'])->startedBy())->toBe('Pushed by Ava Morgan')
        ->and(stateDeployment(['status' => 'cancelled', 'log' => 'Included in deployment #4'])->startedBy())->toBe('Queued by Ava Morgan')
        ->and(stateDeployment(['status' => 'success'])->startedBy())->toBe('Released by Ava Morgan')
        ->and(stateDeployment(['status' => 'success'], 'preview')->startedBy())->toBe('Started by Ava Morgan')
        ->and(stateDeployment(['status' => 'success', 'triggered_by' => null])->startedBy())->toBe('Lifna');
});

test('a missing duration is explained, and no time at all is still a duration', function (): void {
    expect(stateDeployment(['status' => 'queued'])->durationLabel())->toBe('Not started')
        ->and(stateDeployment(['status' => 'running'])->durationLabel())->toBe('Still running')
        ->and(stateDeployment(['status' => 'success'])->durationLabel())->toBe('Not recorded')
        ->and(stateDeployment(['status' => 'success', 'duration_seconds' => 0])->durationLabel())->toBe('0s');
});

test('deployment history keeps the environment’s sections and names no waiting change as released', function (): void {
    $deployment = stateDeployment(['status' => 'queued', 'commit_message' => 'New banner']);
    $site = $deployment->site()->firstOrFail();

    $this->actingAs($site->user)->get(route('deployments.index', [$site->slug, 'env' => 'main']))->assertOk()
        ->assertSee('data-environment-tabs', false)
        ->assertSee('href="' . route('environments.show', [$site->slug, 'main']) . '"', false)
        ->assertSee('Queued by Ava Morgan')
        ->assertDontSee('Released by')
        ->assertSee('Not started')
        ->assertDontSee('>None<', false);
});

test('a preview offers the same actions as Production, off until it is running', function (): void {
    $deployment = stateDeployment(['status' => 'success'], 'preview');
    $site = $deployment->site()->firstOrFail();
    $environment = $deployment->environment()->firstOrFail();

    $environment->update(['server_path' => null]);
    $this->actingAs($site->user)->get(route('environments.show', [$site->slug, 'main']))->assertOk()
        ->assertSee('Admin')->assertSee('Open console')->assertSee('This environment has no running copy yet')
        ->assertDontSee(route('environments.open', [$site->slug, 'main']) . '" target', false);

    $environment->update(['server_path' => '/srv/acme']);
    $this->get(route('environments.show', [$site->slug, 'main']))->assertOk()->assertDontSee('This environment has no running copy yet');
});
