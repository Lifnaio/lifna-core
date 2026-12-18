<?php

use App\Models\User;
use App\Services\RunnerRolloutService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Role;

function runnerRolloutEvents(): array
{
    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_contains((string) $event->command, 'lifna:refresh-runner-containers'))
        ->values()
        ->all();
}

test('the nightly rollout runs without a configured canary and stops on failure', function (): void {
    config(['lifna.docker.runner_auto_rollout' => true, 'lifna.docker.runner_rollout_canary' => '']);
    [$nightly] = runnerRolloutEvents();

    expect($nightly->filtersPass(app()))->toBeTrue()
        ->and($nightly->command)->toContain('--recreate')
        ->and($nightly->command)->toContain('--stop-on-failure')
        ->and($nightly->command)->not->toContain('--canary');

    config(['lifna.docker.runner_auto_rollout' => false]);
    expect($nightly->filtersPass(app()))->toBeFalse();
});

test('roll out now starts the rollout at the next minute and only once', function (): void {
    [, $now] = runnerRolloutEvents();
    $rollouts = app(RunnerRolloutService::class);

    expect($now->expression)->toBe('* * * * *')
        ->and($now->filtersPass(app()))->toBeFalse();

    $rollouts->request(User::factory()->create(['name' => 'Ops']));
    expect($now->filtersPass(app()))->toBeTrue();

    $lock = $rollouts->lock();
    $lock->get();
    expect($now->filtersPass(app()))->toBeFalse();
    $lock->release();

    $now->callBeforeCallbacks(app());
    expect($rollouts->isRequested())->toBeFalse();
});

test('an admin can ask for a rollout straight away', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin', 'name' => 'Ops']);
    $admin->assignRole('admin');
    Cache::put('lifna.runner_digest.lifnaio/drupal-runner:8.3', 'sha256:' . str_repeat('a', 64));

    $this->actingAs($admin)->post(route('admin.servers.runner-rollout'))
        ->assertRedirect(route('admin.servers'))
        ->assertSessionHas('success');

    expect(app(RunnerRolloutService::class)->pendingRequest()['user'])->toBe('Ops')
        ->and(Cache::has('lifna.runner_digest.lifnaio/drupal-runner:8.3'))->toBeFalse();
});

test('customers cannot start a rollout', function (): void {
    $this->actingAs(User::factory()->create())->post(route('admin.servers.runner-rollout'))->assertForbidden();

    expect(app(RunnerRolloutService::class)->isRequested())->toBeFalse();
});

test('the servers page shows the last rollout and the roll out now button', function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    app(RunnerRolloutService::class)->recordResult(false, 'Checked 3 environment(s). Recreated: 1. Still on an older image: 0. Failed: 1.', "demo/dev: recreated but unhealthy. HTTP 502.\nStopping at the first failure.");

    $this->actingAs($admin)->get(route('admin.servers'))
        ->assertOk()
        ->assertSee('Runner image rollout')
        ->assertSee('Roll out now')
        ->assertSee('Last rollout stopped')
        ->assertSee('demo/dev: recreated but unhealthy. HTTP 502.');
});
