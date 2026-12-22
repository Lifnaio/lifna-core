<?php

use App\Jobs\RunScheduledWorkerJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\EnvironmentWorkerRun;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentWorkerService;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

function workerPagesSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'status' => 'active']);

    return [$user, $site, $env];
}

/** @param  array<int, string>  $states */
function workerStateProvisioner(array $states = [], string $output = 'done', bool $supported = true, string $logs = ''): void
{
    app()->instance(SiteProvisioningService::class, new class($states, $output, $supported, $logs) extends MockSiteProvisioningService
    {
        public function __construct(private readonly array $states, private readonly string $output, private readonly bool $supported, private readonly string $logs) {}

        public function supportsWorkers(Environment $env): bool
        {
            return $this->supported;
        }

        public function workerStatuses(Environment $env): array
        {
            return $env->workers()->where('type', '!=', 'schedule')->pluck('id')->mapWithKeys(fn (int $id): array => [$id => $this->states])->all();
        }

        public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array
        {
            return ['success' => true, 'output' => $this->logs];
        }

        public function runDeployCommand(Environment $env, string $command): array
        {
            return ['success' => true, 'output' => $this->output, 'exit_code' => 0];
        }
    });
}

test('every run of a job is kept with its trigger, result and redacted output', function (): void {
    [$user, , $env] = workerPagesSite();
    workerStateProvisioner(output: 'STRIPE_SECRET_KEY=' . 'sk_live_' . str_repeat('a1B2', 8));
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create();

    RunScheduledWorkerJob::dispatchSync($job);
    RunScheduledWorkerJob::dispatchSync($job, 'manual', $user->id);

    $runs = $job->runs()->orderBy('id')->get();
    expect($runs)->toHaveCount(2)
        ->and($runs[0]->trigger)->toBe('schedule')
        ->and($runs[0]->status)->toBe('succeeded')
        ->and($runs[0]->duration_seconds)->toBeInt()
        ->and($runs[0]->output)->not->toContain('sk_live_a1B2')
        ->and($runs[1]->trigger)->toBe('manual')
        ->and($runs[1]->user_id)->toBe($user->id)
        ->and($job->fresh()->last_run_output)->not->toContain('sk_live_a1B2');
});

test('a run skipped by a longer one is recorded, and an interrupted run is closed by the next', function (): void {
    [, , $env] = workerPagesSite();
    workerStateProvisioner();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create();
    $lock = Cache::lock("environment-worker-schedule-{$job->id}", 60);
    $lock->get();
    app(EnvironmentWorkerService::class)->runSchedule($job);
    $lock->release();
    $cutOff = $job->runs()->create(['status' => 'running', 'started_at' => now()->subHour()]);

    app(EnvironmentWorkerService::class)->runSchedule($job);

    expect($job->runs()->where('status', 'skipped')->count())->toBe(1)
        ->and($cutOff->fresh()->status)->toBe('failed')
        ->and($cutOff->fresh()->output)->toContain('interrupted')
        ->and($job->runs()->where('status', 'succeeded')->count())->toBe(1);
});

test('only the newest runs of a job are kept', function (): void {
    [, , $env] = workerPagesSite();
    workerStateProvisioner();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create();
    foreach (range(1, EnvironmentWorkerRun::KEEP_PER_WORKER + 3) as $i) {
        $job->runs()->create(['status' => 'succeeded', 'started_at' => now()->subDays($i)]);
    }

    app(EnvironmentWorkerService::class)->runSchedule($job);

    expect($job->runs()->count())->toBe(EnvironmentWorkerRun::KEEP_PER_WORKER)
        ->and($job->runs()->where('started_at', '>', now()->subMinute())->count())->toBe(1);
});

test('the job page lists its runs and shows the output of the one picked', function (): void {
    [$user, $site, $env] = workerPagesSite();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create(['name' => 'Stock sync']);
    $old = $job->runs()->create(['status' => 'failed', 'started_at' => now()->subHours(2), 'output' => 'Feed answered 503']);
    $job->runs()->create(['status' => 'succeeded', 'started_at' => now()->subHour(), 'output' => '14 products updated']);

    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $job->id]))->assertOk()
        ->assertSee('Latest output')->assertSee('14 products updated')->assertDontSee('Feed answered 503')
        ->assertSee('data-run-row="' . $old->id . '"', false);
    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $job->id, 'run' => $old->id]))->assertOk()
        ->assertSee('Feed answered 503')->assertDontSee('14 products updated');
});

test('a job run before history was kept still shows its last output', function (): void {
    [$user, $site, $env] = workerPagesSite();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create(['last_run_at' => now()->subHour(), 'last_run_ok' => false, 'last_run_output' => 'Old failure text']);

    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $job->id]))->assertOk()->assertSee('Old failure text');
});

test('Run now queues a manual run, but not while the environment is off', function (): void {
    Queue::fake();
    [$user, $site, $env] = workerPagesSite();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create(['enabled' => false]);
    $url = route('environments.workers.run', [$site->slug, $env->slug, $job->id]);

    $this->actingAs($user)->post($url)->assertRedirect(route('sites.workers.show', [$site->slug, $job->id]));
    Queue::assertPushed(RunScheduledWorkerJob::class, fn (RunScheduledWorkerJob $queued): bool => $queued->trigger === 'manual' && $queued->userId === $user->id);

    $env->update(['status' => 'paused']);
    $this->actingAs($user)->post($url)->assertSessionHas('error');
    Queue::assertPushed(RunScheduledWorkerJob::class, 1);
});

test('people who cannot manage the site cannot open, run or read jobs, and ids stay inside their site', function (): void {
    Queue::fake();
    [$user, $site, $env] = workerPagesSite();
    $job = EnvironmentWorker::factory()->for($env)->schedule()->create();
    $elsewhere = EnvironmentWorker::factory()->schedule()->create();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)->get(route('sites.workers.show', [$site->slug, $job->id]))->assertForbidden();
    $this->actingAs($stranger)->get(route('sites.jobs.lifna-cron', $site->slug))->assertForbidden();
    $this->actingAs($stranger)->get(route('sites.jobs.next-runs', [$site->slug, 'schedule' => '* * * * *']))->assertForbidden();
    $this->actingAs($stranger)->post(route('environments.workers.run', [$site->slug, $env->slug, $job->id]))->assertForbidden();
    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $elsewhere->id]))->assertNotFound();
    $this->actingAs($user)->post(route('environments.workers.run', [$site->slug, $env->slug, $elsewhere->id]))->assertNotFound();
    Queue::assertNothingPushed();
});

test('a worker reads as running, restarting, stopped or paused from its processes', function (array $states, bool $enabled, string $key, string $label): void {
    [$user, $site, $env] = workerPagesSite();
    workerStateProvisioner($states);
    $worker = EnvironmentWorker::factory()->for($env)->create(['processes' => 2, 'enabled' => $enabled]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))->assertOk()
        ->assertSee('data-state="' . $key . '"', false)->assertSee($label);
    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $worker->id]))->assertOk()->assertSee('data-state="' . $key . '"', false);
})->with([
    'all up' => [[1 => 'running', 2 => 'running'], true, 'running', 'Running'],
    'one up' => [[1 => 'running', 2 => 'exited'], true, 'partial', '1 of 2 running'],
    'looping' => [[1 => 'restarting', 2 => 'restarting'], true, 'restarting', 'keeps restarting'],
    'stopped' => [[1 => 'exited', 2 => 'exited'], true, 'failed', 'has stopped'],
    'paused' => [[], false, 'paused', 'Paused'],
]);

test('the worker page shows its log with secrets hidden', function (): void {
    [$user, $site, $env] = workerPagesSite();
    workerStateProvisioner([1 => 'running'], logs: "Processed 5 items\nSTRIPE_SECRET_KEY=" . 'sk_live_' . str_repeat('a1B2', 8));
    $worker = EnvironmentWorker::factory()->for($env)->create();

    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $worker->id]))->assertOk()
        ->assertSee('data-worker-log', false)->assertSee('Processed 5 items')->assertDontSee('sk_live_a1B2');
});

test('a server that cannot run workers says so instead of offering them', function (): void {
    [$user, $site, $env] = workerPagesSite();
    workerStateProvisioner(supported: false);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))->assertOk()
        ->assertSee('This server does not run workers yet')->assertDontSee('data-add-worker', false)->assertSee('data-add-job', false);
});

test('a job runs in the time zone chosen for it', function (): void {
    [$user, $site, $env] = workerPagesSite();
    $this->travelTo(Carbon\Carbon::parse('2026-07-01 00:30', 'UTC'));

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'name' => 'Export', 'type' => 'schedule', 'command' => 'drush export', 'schedule' => '0 3 * * *', 'timezone' => 'Europe/London', 'enabled' => 1,
    ])->assertSessionHasNoErrors();
    $job = $env->workers()->firstOrFail();

    expect($job->timezone)->toBe('Europe/London')
        ->and($job->isDue(Carbon\Carbon::parse('2026-07-01 02:00', 'UTC')))->toBeTrue()
        ->and($job->isDue(Carbon\Carbon::parse('2026-07-01 03:00', 'UTC')))->toBeFalse()
        ->and($job->nextRunAt()?->format('H:i'))->toBe('03:00');

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'name' => 'Bad', 'type' => 'schedule', 'command' => 'drush export', 'schedule' => '0 3 * * *', 'timezone' => 'Mars/Olympus',
    ])->assertSessionHasErrors('timezone');
});

test('the schedule box is told the next runs, or that the expression is wrong', function (): void {
    [$user, $site] = workerPagesSite();
    $this->travelTo(Carbon\Carbon::parse('2026-12-22 10:05', 'UTC'));

    $this->actingAs($user)->getJson(route('sites.jobs.next-runs', [$site->slug, 'schedule' => '*/15 * * * *']))
        ->assertOk()->assertJson(['valid' => true, 'description' => 'Every 15 minutes', 'runs' => ['10:15', '10:30', '10:45'], 'timezone' => 'UTC']);
    $this->actingAs($user)->getJson(route('sites.jobs.next-runs', [$site->slug, 'schedule' => 'often']))->assertOk()->assertJson(['valid' => false, 'runs' => []]);
});

test('Lifna\'s own cron has a history page with the output of each run', function (): void {
    [$user, $site, $env] = workerPagesSite();
    Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'cron', 'status' => 'failed', 'message' => 'Cron failed.', 'log' => 'Search server is not reachable', 'started_at' => now()]);

    $this->actingAs($user)->get(route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug]))->assertOk()
        ->assertSee('Run history')->assertSee('Search server is not reachable');
});

test('the add forms can switch environment without losing what was typed, and come back to it after an error', function (): void {
    [$user, $site] = workerPagesSite();
    $test = Environment::factory()->for($site)->create(['name' => 'develop', 'slug' => 'develop', 'type' => 'development', 'status' => 'active']);

    $this->actingAs($user)->get(route('sites.jobs.create', $site->slug))->assertOk()->assertSee('data-form-env', false)
        ->assertSee('environments\/develop\/workers', false);
    $this->actingAs($user)->from(route('sites.jobs.create', $site->slug))->followingRedirects()
        ->post(route('environments.workers.store', [$site->slug, $test->slug]), ['env' => 'develop', 'name' => 'Broken job', 'type' => 'schedule', 'command' => 'drush x', 'schedule' => 'custom', 'schedule_custom' => 'often'])
        ->assertSee('Broken job')->assertSee('action="' . route('environments.workers.store', [$site->slug, 'develop']) . '"', false);
});
