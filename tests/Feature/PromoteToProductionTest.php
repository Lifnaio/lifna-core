<?php

use App\Jobs\DeployEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;

test('owner can promote a non-prod env to production', function () {
    Queue::fake();

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $prod = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'slug' => 'main',
        'branch' => 'main',
    ]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
        'branch' => 'develop',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertRedirect()
        ->assertSessionHas('success');

    $action = Action::query()
        ->where('site_id', $site->id)
        ->where('environment_id', $prod->id)
        ->where('type', 'promote')
        ->latest('id')
        ->first();

    expect($action)->not->toBeNull()
        ->and($action->status)->toBe('success')
        ->and($action->metadata)->toMatchArray([
            'source_env'    => 'develop',
            'source_branch' => 'develop',
            'target_branch' => 'main',
        ]);

    // Successful promote queues a deploy of the new prod HEAD.
    Queue::assertPushed(DeployEnvironmentJob::class);

    // …and creates a separate pending deploy Action so the timeline shows it.
    $deployAction = Action::where('site_id', $site->id)
        ->where('environment_id', $prod->id)
        ->where('type', 'deploy')
        ->latest('id')
        ->first();
    expect($deployAction)->not->toBeNull()
        ->and($deployAction->status)->toBe('pending');
});

test('cannot promote production to itself', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $prod = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $prod->slug]))
        ->assertSessionHasErrors('error');
});

test('promote rejects non-owner', function () {
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'production']);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
    ]);

    $this->actingAs(User::factory()->create())
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertForbidden();
});

test('promote with no production env errors out', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertSessionHasErrors('error');
});

test('promote rejects when source and target are on the same branch', function () {
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'slug' => 'main',
        'branch' => 'main',
    ]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
        'branch' => 'main',  // same branch as prod — nothing to promote
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertSessionHasErrors('error');
});

test('promote fails the action when the merge conflicts', function () {
    Queue::fake();

    // Stub the provisioner so mergeBranch returns false (simulating a Git
    // conflict). The Mock service always returns true, which is fine for
    // the happy path but obscures the failure path entirely.
    $stub = new class extends \App\Services\MockSiteProvisioningService {
        public function mergeBranch(\App\Models\Site $site, string $from, string $into): bool
        {
            return false;
        }
    };
    app()->instance(SiteProvisioningService::class, $stub);

    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $prod = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'production',
        'slug' => 'main',
        'branch' => 'main',
    ]);
    $dev = Environment::factory()->create([
        'site_id' => $site->id,
        'type' => 'development',
        'slug' => 'develop',
        'branch' => 'develop',
    ]);

    $this->actingAs($owner)
        ->post(route('environments.promote', [$site->slug, $dev->slug]))
        ->assertSessionHasErrors('error');

    $action = Action::query()
        ->where('site_id', $site->id)
        ->where('environment_id', $prod->id)
        ->where('type', 'promote')
        ->latest('id')
        ->first();

    expect($action)->not->toBeNull()
        ->and($action->status)->toBe('failed');

    // No deploy queued when the merge fails.
    Queue::assertNotPushed(DeployEnvironmentJob::class);
});
