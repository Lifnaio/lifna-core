<?php

declare(strict_types=1);

use App\Enums\PilotTaskState;
use App\Jobs\CreateBackupJob;
use App\Jobs\DiscardPilotEnvironmentJob;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\ProcessDeletionJob;
use App\Jobs\RestartEnvironmentJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\PodAgentUpgradeService;
use App\Services\PodJobRunner;
use App\Services\QueueBacklog;
use App\Services\QueueJobStopper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['queue.default' => 'database']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin', 'name' => 'Robin']);
    $this->admin->assignRole('admin');
    $this->pod = Server::factory()->create(['slug' => 'pod-1', 'capabilities' => ['environment.health@1']]);
    $this->env = Environment::factory()->for(Site::factory()->create(['slug' => 'acme']))->create(['slug' => 'main', 'server_id' => $this->pod->id]);
    $this->jobUuid = fn (): string => (string) json_decode((string) DB::table('jobs')->latest('id')->value('payload'), true)['uuid'];
    $this->stop = fn (string $uuid) => $this->actingAs($this->admin)->delete(route('admin.queue.stop', $uuid));
    $this->podJob = fn (array $attributes = []): PodJob => PodJob::create([
        'job_id' => 'job-' . PodJob::count(), 'server_id' => $this->pod->id, 'environment_id' => $this->env->id, 'operation' => 'environment.health', 'operation_version' => 1,
        'params' => [], 'idempotency_key' => 'key-' . PodJob::count(), 'status' => 'running', 'timeout_seconds' => 900, 'expires_at' => now()->addHour(), ...$attributes,
    ]);
});

/** Runs one step on a Pod, as most jobs do. */
class StoppableTestJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<array{success: bool, error: string|null}> */
    public static array $steps = [];

    public function __construct(public readonly int $serverId, public readonly bool $releases = false) {}

    public function handle(PodJobRunner $runner): void
    {
        $server = Server::findOrFail($this->serverId);
        self::$steps[] = $first = $runner->run($server, 'environment.health', []);
        // A clean-up step after the stop must still run.
        self::$steps[] = $runner->run($server, 'environment.health', []);
        if ($this->releases) {
            $this->release();

            return;
        }
        throw new RuntimeException((string) $first['error']);
    }
}

function restartAction(Environment $env, string $status = 'pending'): Action
{
    return Action::create(['site_id' => $env->site_id, 'environment_id' => $env->id, 'type' => 'restart', 'status' => $status, 'message' => 'Restart queued.']);
}

test('stopping a waiting job takes it off the queue and closes its action', function (): void {
    $action = restartAction($this->env);
    RestartEnvironmentJob::dispatch($this->env->id, $action->id, 'Restarted.', 'Restart failed.')->onQueue('provisioning');

    ($this->stop)(($this->jobUuid)())->assertRedirect(route('admin.queue'))->assertSessionHas('success', 'Job stopped before it started.');

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toBe('Restart failed. Stopped by Lifna.');
});

test('only admins can stop jobs', function (): void {
    CreateBackupJob::dispatch($this->env->site, $this->env)->onQueue('backups');
    $podJob = ($this->podJob)();

    $this->actingAs(User::factory()->create())->delete(route('admin.queue.stop', ($this->jobUuid)()))->assertForbidden();
    $this->delete(route('admin.queue.stop-pod-job', $podJob))->assertForbidden();

    expect(DB::table('jobs')->count())->toBe(1)->and($podJob->fresh()->cancel_requested_at)->toBeNull();
});

test('stopping a running job cancels its step on the pod, lets it clean up and does not retry it', function (bool $releases): void {
    StoppableTestJob::$steps = [];
    dispatch((new StoppableTestJob($this->pod->id, $releases))->onQueue('default'));
    $uuid = ($this->jobUuid)();
    $asked = false;
    Sleep::fake();
    Sleep::whenFakingSleep(function () use (&$asked, $uuid): void {
        $job = PodJob::latest('id')->first();
        if (! $asked) {
            $asked = true;
            $job->update(['status' => 'running']);
            ($this->stop)($uuid)->assertSessionHas('success', 'Asked the worker to stop. It stops at its current step on the Pod, then cleans up.');

            return;
        }
        // The Pod reports back: cancelled where Core asked, done otherwise.
        $job->update(['status' => $job->cancel_requested_at ? 'cancelled' : 'succeeded', 'finished_at' => now()]);
    });

    Artisan::call('queue:work', ['--once' => true, '--queue' => 'default', '--sleep' => 0]);

    expect(StoppableTestJob::$steps)->toHaveCount(2)
        ->and(StoppableTestJob::$steps[0]['success'])->toBeFalse()
        ->and(StoppableTestJob::$steps[0]['error'])->toBe('Stopped by Lifna.')
        ->and(StoppableTestJob::$steps[1]['success'])->toBeTrue()
        ->and(DB::table('jobs')->count())->toBe(0);
})->with(['a job that fails' => false, 'a job that puts itself back' => true]);

test('a job whose worker never answers can be cleared after two minutes', function (): void {
    $action = restartAction($this->env, 'running');
    RestartEnvironmentJob::dispatch($this->env->id, $action->id, 'Restarted.', 'Restart failed.')->onQueue('provisioning');
    DB::table('jobs')->update(['reserved_at' => now()->subMinutes(5)->getTimestamp()]);
    $uuid = ($this->jobUuid)();

    ($this->stop)($uuid);
    $this->get(route('admin.queue'))->assertSee('Stopping');
    expect(DB::table('jobs')->count())->toBe(1)->and($action->fresh()->status)->toBe('running');

    $this->travel(QueueJobStopper::ANSWER_SECONDS + 1)->seconds();
    $this->get(route('admin.queue'))->assertSee('hasn’t answered');
    ($this->stop)($uuid);

    expect(DB::table('jobs')->count())->toBe(0)->and($action->fresh()->status)->toBe('failed');
});

test('a deploy that is already changing the site cannot be stopped', function (): void {
    $action = Action::create(['site_id' => $this->env->site_id, 'environment_id' => $this->env->id, 'type' => 'deploy', 'status' => 'running', 'message' => 'Deploying', 'metadata' => ['changing_site' => true]]);
    App\Jobs\DeployEnvironmentJob::dispatch($this->env->site, $this->env, 'main', null, 'manual', $action->id)->onQueue('deployments');
    DB::table('jobs')->update(['reserved_at' => now()->getTimestamp()]);
    $podJob = ($this->podJob)();

    ($this->stop)(($this->jobUuid)())->assertSessionHas('error');
    $this->delete(route('admin.queue.stop-pod-job', $podJob))->assertSessionHas('error');

    expect(app(QueueJobStopper::class)->status(($this->jobUuid)()))->toBeNull()
        ->and($podJob->fresh()->cancel_requested_at)->toBeNull();
});

test('deletions cannot be stopped', function (): void {
    DB::table('jobs')->insert(['queue' => 'deletions', 'payload' => json_encode(['uuid' => $uuid = (string) Str::uuid(), 'displayName' => ProcessDeletionJob::class, 'data' => ['commandName' => ProcessDeletionJob::class, 'command' => '']]), 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);

    ($this->stop)($uuid)->assertSessionHas('error');

    expect(DB::table('jobs')->count())->toBe(1);
});

test('a security update waiting for its next check shows its site, and stopping it cancels the run', function (): void {
    $this->freezeSecond();
    $task = PilotTask::create(['site_id' => $this->env->site_id, 'type' => 'security_update', 'state' => PilotTaskState::CiPending, 'environment_id' => $this->env->id, 'branch' => 'pilot/security/run-1']);
    PreparePilotSecurityUpdateJob::dispatch($task->id)->onQueue('security-updates')->delay(120);
    $uuid = ($this->jobUuid)();

    expect(app(QueueBacklog::class)->jobs()[0])->toMatchArray(['uuid' => $uuid, 'subject' => 'acme/main', 'state' => 'delayed']);
    $this->actingAs($this->admin)->get(route('admin.queue'))->assertSee('Prepare pilot security update')->assertSee('In 2m 0s');

    ($this->stop)($uuid)->assertSessionHas('success');

    expect($task->fresh()->state)->toBe(PilotTaskState::Cancelled)
        ->and(app(QueueBacklog::class)->find($uuid))->toBeNull()
        ->and(DB::table('jobs')->pluck('payload')->map(fn (string $payload): mixed => json_decode($payload, true)['displayName'])->all())->toBe([DiscardPilotEnvironmentJob::class]);
});

test('stopping a pod job cancels it, except a pod’s own upgrade', function (): void {
    $queued = ($this->podJob)(['status' => 'queued']);
    $running = ($this->podJob)();
    $upgrade = ($this->podJob)(['operation' => PodAgentUpgradeService::OPERATION, 'environment_id' => null]);
    $this->actingAs($this->admin);

    $this->delete(route('admin.queue.stop-pod-job', $queued))->assertSessionHas('success', 'Pod job stopped before it started.');
    $this->delete(route('admin.queue.stop-pod-job', $running))->assertSessionHas('success', 'Asked the Pod to stop. It stops the next time it reports in.');
    $this->delete(route('admin.queue.stop-pod-job', $upgrade))->assertSessionHas('error');

    expect($queued->fresh()->status)->toBe('cancelled')
        ->and($running->fresh()->cancel_requested_at)->not->toBeNull()
        ->and($upgrade->fresh()->cancel_requested_at)->toBeNull();
});
