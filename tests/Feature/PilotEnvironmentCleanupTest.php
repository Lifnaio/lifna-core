<?php

use App\Enums\PilotTaskState;
use App\Jobs\DiscardPilotEnvironmentJob;
use App\Models\Environment;
use App\Models\Site;
use App\Services\PilotEnvironmentService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

function pilotTaskWithPreview(Site $site, PilotTaskState $state = PilotTaskState::Planning): array
{
    $task = pilotSecurityTask($site);
    $environment = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'slug' => 'security-' . $task->id, 'branch' => $task->branch, 'status' => 'paused']);
    $task->update(['environment_id' => $environment->id, 'state' => $state, 'expires_at' => now()->addDays(7)]);

    return [$task->refresh(), $environment];
}

test('cancelling a Pilot run deletes its preview environment', function (): void {
    [$user, $site] = pilotSecurityOwner();
    [$task, $environment] = pilotTaskWithPreview($site);

    $this->actingAs($user)->post(route('security-updates.cancel', [$site->slug, $task]))->assertSessionHas('success');

    expect($task->refresh()->state)->toBe(PilotTaskState::Cancelled)
        ->and($task->environment_id)->toBeNull()
        ->and($environment->refresh()->trashed())->toBeTrue()
        ->and($task->events()->where('type', 'environment_cleaned')->value('message'))
        ->toBe("Temporary security environment deleted after {$user->name} cancelled the run.");
});

test('cancelling while Pilot is still preparing deletes the preview once the job lets go', function (): void {
    Queue::fake();
    [$user, $site] = pilotSecurityOwner();
    [$task, $environment] = pilotTaskWithPreview($site);

    $this->actingAs($user)->post(route('security-updates.cancel', [$site->slug, $task]))->assertSessionHas('success');
    Queue::assertPushedOn('provisioning', DiscardPilotEnvironmentJob::class, fn (DiscardPilotEnvironmentJob $job): bool => $job->taskId === $task->id);

    $lock = Cache::lock('pilot-preparation:' . $task->id, 60);
    $lock->get();
    expect(app(PilotEnvironmentService::class)->discard($task, 'Deleted.'))->toBeFalse()
        ->and($environment->refresh()->trashed())->toBeFalse();
    $lock->release();

    (new DiscardPilotEnvironmentJob($task->id, 'Deleted.'))->handle(app(PilotEnvironmentService::class));
    expect($environment->refresh()->trashed())->toBeTrue()
        ->and($task->refresh()->environment_id)->toBeNull();
});

test('rerunning a stopped Pilot run deletes the old preview', function (): void {
    Queue::fake([App\Jobs\PreparePilotSecurityUpdateJob::class]);
    [$user, $site] = pilotSecurityOwner();
    [$task, $environment] = pilotTaskWithPreview($site, PilotTaskState::NeedsReview);
    $task->update(['security_audit_id' => $task->finding->security_audit_id]);

    $this->actingAs($user)->post(route('security-updates.rerun', [$site->slug, $task]));

    expect($task->refresh()->state)->toBe(PilotTaskState::Superseded)
        ->and($task->environment_id)->toBeNull()
        ->and($environment->refresh()->trashed())->toBeTrue();
});

test('discard refuses to delete an environment that is not a Pilot preview', function (): void {
    $site = Site::factory()->create();
    $task = pilotSecurityTask($site);
    $production = Environment::factory()->create(['site_id' => $site->id, 'type' => 'production', 'branch' => 'main']);
    $task->update(['environment_id' => $production->id, 'state' => PilotTaskState::Cancelled]);

    expect(fn () => app(PilotEnvironmentService::class)->discard($task, 'Deleted.'))->toThrow(RuntimeException::class);
    expect($production->refresh()->trashed())->toBeFalse();
});

test('cleanup removes previews of cancelled and replaced runs and orphaned previews', function (): void {
    // One task per site: the finding helper creates the same advisory each time.
    $site = Site::factory()->create();
    [$cancelled, $cancelledEnv] = pilotTaskWithPreview($site, PilotTaskState::Cancelled);
    [, $supersededEnv] = pilotTaskWithPreview(Site::factory()->create(), PilotTaskState::Superseded);
    [$open, $openEnv] = pilotTaskWithPreview(Site::factory()->create(), PilotTaskState::ReadyForReview);
    $orphan = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'slug' => 'security-999', 'created_at' => now()->subDays(2)]);
    $fresh = Environment::factory()->create(['site_id' => $site->id, 'type' => 'update', 'slug' => 'security-1000']);

    $this->artisan('lifna:cleanup-pilot-environments --dry-run')->expectsOutputToContain('3 security update environment(s) would be deleted')->assertSuccessful();
    expect($cancelledEnv->refresh()->trashed())->toBeFalse();

    $this->artisan('lifna:cleanup-pilot-environments')->expectsOutputToContain('Cleaned 3 security update environment(s)')->assertSuccessful();

    expect($cancelledEnv->refresh()->trashed())->toBeTrue()
        ->and($supersededEnv->refresh()->trashed())->toBeTrue()
        ->and($orphan->refresh()->trashed())->toBeTrue()
        ->and($openEnv->refresh()->trashed())->toBeFalse()
        ->and($fresh->refresh()->trashed())->toBeFalse()
        ->and($cancelled->refresh()->environment_id)->toBeNull()
        ->and($open->refresh()->environment_id)->toBe($openEnv->id)
        ->and($cancelled->events()->where('type', 'environment_cleaned')->value('message'))
        ->toBe('Temporary security environment deleted because the run was cancelled.');
});
