<?php

use App\Jobs\RunScheduledWorkerJob;
use App\Models\Action;
use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\DeploymentService;
use App\Services\EnvironmentWorkerService;
use App\Services\ExecutionTargetResolver;
use App\Services\LifnaManagedCron;
use App\Services\MockSiteProvisioningService;
use App\Services\PodPlacementService;
use App\Services\PodSiteProvisioningService;
use App\Services\RealSiteProvisioningService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function workersSite(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'status' => 'active',
    ]);

    return [$user, $site, $env];
}

function workerRecordingProvisioner(bool $commandSucceeds = true): MockSiteProvisioningService
{
    return new class($commandSucceeds) extends MockSiteProvisioningService
    {
        public array $syncs = [];

        public array $commands = [];

        public function __construct(private readonly bool $commandSucceeds) {}

        public function syncWorkers(Environment $env, bool $restart = false): array
        {
            $this->syncs[] = $restart ? 'restart' : 'sync';

            return parent::syncWorkers($env, $restart);
        }

        public function runDeployCommand(Environment $env, string $command): array
        {
            $this->commands[] = $command;

            return $this->commandSucceeds
                ? ['success' => true, 'output' => "ran {$command}\n", 'exit_code' => 0]
                : ['success' => false, 'output' => "{$command} exploded", 'exit_code' => 1];
        }
    };
}

function workerFakeDocker(string $psOutput = ''): array
{
    $capture = storage_path('framework/testing/docker-calls-' . Str::random(8) . '.txt');
    $script = storage_path('framework/testing/fake-docker-' . Str::random(8));
    File::ensureDirectoryExists(dirname($script));
    $escapedCapture = escapeshellarg($capture);
    $escapedPs = escapeshellarg($psOutput);
    file_put_contents($script, <<<SH
#!/usr/bin/env sh
{ printf '%s\\037' "\$@"; printf '\\n'; } >> {$escapedCapture}
if [ "\$1" = "ps" ]; then printf '%s' {$escapedPs}; fi
exit 0
SH);
    chmod($script, 0755);
    config(['lifna.docker.binary' => $script]);

    return [$script, $capture];
}

/** @return list<list<string>> */
function workerDockerCalls(string $capture): array
{
    if (! is_file($capture)) {
        return [];
    }

    return array_map(
        fn (string $line): array => array_values(array_filter(explode("\037", $line), fn (string $part): bool => $part !== '')),
        file($capture, FILE_IGNORE_NEW_LINES),
    );
}

test('a queue worker runs each queue with drush in turn', function (): void {
    $worker = EnvironmentWorker::factory()->make(['queues' => ['search_api_index_task', 'mail'], 'time_limit' => 120]);

    expect($worker->commandLine())->toBe('drush queue:run search_api_index_task --time-limit=120 && drush queue:run mail --time-limit=120')
        ->and(EnvironmentWorker::factory()->make(['time_limit' => 0])->commandLine())->toBe('drush queue:run default')
        ->and(EnvironmentWorker::factory()->custom('drush search-api:index')->make()->commandLine())->toBe('drush search-api:index');
});

test('a scheduled job knows when it is due and recognises Drupal cron', function (): void {
    $worker = EnvironmentWorker::factory()->schedule('*/15 * * * *', 'drush cron')->make();

    expect($worker->isDue(now()->setTime(10, 30)))->toBeTrue()
        ->and($worker->isDue(now()->setTime(10, 31)))->toBeFalse()
        ->and($worker->runsDrupalCron())->toBeTrue()
        ->and(EnvironmentWorker::factory()->schedule(command: 'vendor/bin/drush core:cron')->make()->runsDrupalCron())->toBeTrue()
        ->and(EnvironmentWorker::factory()->schedule(command: 'drush cron:run-later')->make()->runsDrupalCron())->toBeFalse()
        ->and(EnvironmentWorker::factory()->make()->isDue())->toBeFalse();
});

test('the old workers page redirects to Workers and jobs in Settings', function (): void {
    [$user, $site, $env] = workersSite();

    $this->actingAs($user)->get(route('environments.workers', [$site->slug, $env->slug]))
        ->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]));
});

test('an empty Workers and jobs tab offers the two add forms and Drupal cron', function (): void {
    [$user, $site, $env] = workersSite();
    config(['lifna.docker.enabled' => false]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('No workers on Production')
        ->assertSee('Drupal cron is not running on Production')
        ->assertSee(route('sites.workers.create', [$site->slug, 'env' => $env->slug]))
        ->assertSee(route('sites.jobs.create', [$site->slug, 'env' => $env->slug]))
        ->assertSee(route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron']));
});

test('Lifna\'s own cron shows as a row in the jobs list when Lifna runs it', function (): void {
    [$user, $site, $env] = workersSite();
    config(['lifna.docker.enabled' => true]);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('data-lifna-cron', false)
        ->assertSee('Run by Lifna')
        ->assertSee('Every 15 minutes')
        ->assertDontSee('Drupal cron is not running');

    EnvironmentWorker::factory()->for($env)->schedule('*/30 * * * *', 'drush cron')->create(['name' => 'My cron']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertOk()
        ->assertDontSee('data-lifna-cron', false)
        ->assertSee('My cron')
        ->assertSee('Every 30 minutes');
});

test('Lifna\'s own cron shows for a site on a Pod, where the scheduler runs it too', function (): void {
    [$user, $site, $env] = workersSite();
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);
    $pod = Server::create(['name' => 'Pod One', 'slug' => 'pod-one', 'provider' => 'manual', 'status' => 'active']);
    $env->update(['server_id' => $pod->id]);
    $page = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);
    Action::create(['site_id' => $site->id, 'environment_id' => $env->id, 'type' => 'cron', 'status' => 'success', 'message' => 'Cron ran.']);

    $this->actingAs($user)->get($page)->assertOk()
        ->assertSee('data-lifna-cron', false)
        ->assertSee('Every 15 minutes')
        ->assertDontSee('Drupal cron is not running');
    $this->actingAs($user)->get(route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug]))->assertOk()
        ->assertDontSee('Lifna is not running cron');
    $this->actingAs($user)->get(route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron']))->assertOk()
        ->assertSee('Lifna stops its own cron run');

    EnvironmentWorker::factory()->for($env)->schedule('*/30 * * * *', 'drush cron')->create(['name' => 'My cron']);

    $this->actingAs($user)->get($page)->assertOk()
        ->assertDontSee('data-lifna-cron', false)
        ->assertSee('own Drupal cron is off on Production');
});

test('the Workers pages and Run now still answer while the Pod is offline', function (): void {
    [$user, $site, $env] = workersSite();
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);
    $pod = Server::create(['name' => 'Pod One', 'slug' => 'pod-one', 'provider' => 'manual', 'status' => 'offline']);
    $env->update(['server_id' => $pod->id]);
    $worker = EnvironmentWorker::factory()->for($env)->create(['name' => 'Mail queue']);
    $local = new RealSiteProvisioningService;
    app()->instance(SiteProvisioningService::class, new RoutingSiteProvisioningService(
        $local, new ExecutionTargetResolver($local), app(PodSiteProvisioningService::class), app(PodPlacementService::class),
    ));
    $page = route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]);

    $this->actingAs($user)->get($page)->assertOk()
        ->assertSee('This server does not run workers yet')
        ->assertSee('Mail queue');
    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $worker->id]))->assertOk();

    $this->actingAs($user)->from($page)->post(route('environments.run-cron', [$site->slug, $env->slug]))
        ->assertRedirect($page)->assertSessionHasErrors('error');
    expect(Action::where('type', 'cron')->sole()->status)->toBe('failed');
});

test('Drupal cron is only claimed where the server can run it', function (): void {
    [, , $env] = workersSite();
    $cron = app(LifnaManagedCron::class);
    $pod = Server::create(['name' => 'Pod One', 'slug' => 'pod-one', 'provider' => 'manual', 'status' => 'active']);

    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);
    expect($cron->covers($env))->toBeFalse();

    $env->update(['server_id' => $pod->id]);
    expect($cron->covers($env->fresh()))->toBeTrue();

    config(['lifna.pod.enabled' => false]);
    expect($cron->covers($env->fresh()))->toBeFalse();
});

test('Lifna\'s own cron gives no next run while production is not running', function (): void {
    [$user, $site, $env] = workersSite();
    config(['lifna.docker.enabled' => true]);
    $env->update(['status' => 'failed']);

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))->assertOk()
        ->assertSee('When Production is running');
    $this->actingAs($user)->get(route('sites.jobs.lifna-cron', [$site->slug, 'env' => $env->slug]))->assertOk()
        ->assertSee('When Production is running');
});

test('the add worker form offers a Drupal queue worker or a custom process with advanced settings tucked away', function (): void {
    [$user, $site, $env] = workersSite();

    $this->actingAs($user)->get(route('sites.workers.create', [$site->slug, 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('name="type" value="queue"', false)
        ->assertSee('name="type" value="custom"', false)
        ->assertSee('name="queue_scope"', false)
        ->assertSee('<details', false)
        ->assertSee('name="time_limit"', false)
        ->assertSee('name="processes"', false);
});

test('the add scheduled job form offers Drupal presets, plain schedules and the next runs', function (): void {
    [$user, $site, $env] = workersSite();

    $this->actingAs($user)->get(route('sites.jobs.create', [$site->slug, 'env' => $env->slug, 'preset' => 'cron']))
        ->assertOk()
        ->assertSee('name="type" value="schedule"', false)
        ->assertSee('value="drush cron"', false)
        ->assertSee('<option value="*/15 * * * *" selected', false)
        ->assertSee('<option value="custom"', false)
        ->assertSee('name="schedule_custom"', false)
        ->assertSee('data-next-runs', false);
});

test('a worker form with errors goes back to the form', function (): void {
    [$user, $site, $env] = workersSite();
    $form = route('sites.workers.create', [$site->slug, 'env' => $env->slug]);

    $this->actingAs($user)
        ->from($form)
        ->post(route('environments.workers.store', [$site->slug, $env->slug]), ['type' => 'queue', 'queue_scope' => 'some'])
        ->assertRedirect($form)
        ->assertSessionHasErrors(['name', 'queues']);
});

test('a Drupal queue worker for every queue runs Lifna\'s queue command', function (): void {
    [$user, $site, $env] = workersSite();
    app()->instance(SiteProvisioningService::class, workerRecordingProvisioner());

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'name' => 'Drupal queues', 'type' => 'queue', 'queue_scope' => 'all', 'processes' => 1, 'enabled' => '1',
    ])->assertSessionHasNoErrors();

    expect($env->workers()->sole()->commandLine())->toBe(EnvironmentWorker::DRUPAL_QUEUES_COMMAND);
});

test('a scheduled job can use an advanced cron expression', function (): void {
    [$user, $site, $env] = workersSite();

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'name' => 'Nightly report', 'type' => 'schedule', 'command' => 'drush php:script report.php',
        'schedule' => 'custom', 'schedule_custom' => '15 3 * * 1-5', 'enabled' => '1',
    ])->assertSessionHasNoErrors();

    expect($env->workers()->sole()->schedule)->toBe('15 3 * * 1-5');
});

test('the Drupal defaults can each be added in one click and then show as added', function (): void {
    [$user, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);

    foreach (EnvironmentWorker::drupalDefaults() as $key => $default) {
        $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
            'form_id' => "default-{$key}",
            'name' => $default['name'],
            'type' => $default['type'],
            'command' => $default['command'],
            'schedule' => $default['schedule'],
            'sleep' => $default['sleep'],
            'processes' => 1,
            'enabled' => '1',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    $cron = $env->workers()->where('type', 'schedule')->sole();
    $queues = $env->workers()->where('type', 'custom')->sole();

    expect($cron->runsDrupalCron())->toBeTrue()
        ->and($cron->schedule)->toBe('*/15 * * * *')
        ->and($queues->commandLine())->toBe('drush queue:list --field=queue | xargs -r -n1 drush queue:run --time-limit=60')
        ->and($queues->processes)->toBe(1)
        ->and($provisioner->syncs)->toBe(['sync'])
        ->and(EnvironmentWorker::hasDrupalDefault('cron', $env->workers()->get()))->toBeTrue()
        ->and(EnvironmentWorker::hasDrupalDefault('queues', $env->workers()->get()))->toBeTrue();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('Drupal queue worker')
        ->assertSee('Every Drupal queue')
        ->assertDontSee('Drupal cron is not running');
});

test('a Drupal default counts as added when the site already does the same thing its own way', function (): void {
    expect(EnvironmentWorker::hasDrupalDefault('cron', [EnvironmentWorker::factory()->schedule('0 * * * *', 'vendor/bin/drush core:cron')->make()]))->toBeTrue()
        ->and(EnvironmentWorker::hasDrupalDefault('cron', [EnvironmentWorker::factory()->custom('drush cron')->make()]))->toBeFalse()
        ->and(EnvironmentWorker::hasDrupalDefault('queues', [EnvironmentWorker::factory()->make()]))->toBeTrue()
        ->and(EnvironmentWorker::hasDrupalDefault('queues', [EnvironmentWorker::factory()->custom('drush search-api:index')->make()]))->toBeFalse()
        ->and(EnvironmentWorker::hasDrupalDefault('queues', []))->toBeFalse();
});

test('adding a queue worker stores it, records the change and starts it', function (): void {
    [$user, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'form_id' => 'new',
        'name' => 'Search indexing',
        'type' => 'queue',
        'queues' => 'search_api_index_task, mail search_api_index_task',
        'time_limit' => 90,
        'sleep' => 5,
        'processes' => 2,
        'enabled' => '1',
    ])->assertRedirect(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertSessionHas('success', 'Queue worker added. Workers on main are restarting with the change.');

    $worker = $env->workers()->sole();
    $action = Action::where('type', 'workers_change')->sole();

    expect($worker->queues)->toBe(['search_api_index_task', 'mail'])
        ->and($worker->commandLine())->toBe('drush queue:run search_api_index_task --time-limit=90 && drush queue:run mail --time-limit=90')
        ->and($worker->processes)->toBe(2)
        ->and($worker->command)->toBeNull()
        ->and($provisioner->syncs)->toBe(['sync'])
        ->and($action->user_id)->toBe($user->id)
        ->and($action->status)->toBe('success')
        ->and($action->log)->toContain('Processes: 2')
        ->and($action->type_label)->toBe('Workers');

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertOk()
        ->assertSee('Search indexing')
        ->assertSee('Running')
        ->assertSee('2 of 10 processes in use')
        ->assertSee('drush queue:run search_api_index_task --time-limit=90');
});

test('adding a scheduled job does not touch the worker containers', function (): void {
    [$user, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $this->travelTo(now()->setDate(2026, 12, 14)->setTime(10, 2));

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'form_id' => 'new',
        'name' => 'Drupal cron',
        'type' => 'schedule',
        'command' => 'drush cron',
        'schedule' => '*/15   * * * *',
        'processes' => 4,
        'enabled' => '1',
    ])->assertSessionHas('success', 'Scheduled job added. Next run 14 Dec, 10:15 UTC.');

    $worker = $env->workers()->sole();

    expect($worker->schedule)->toBe('*/15 * * * *')
        ->and($worker->processes)->toBe(1)
        ->and($provisioner->syncs)->toBe([]);
});

test('editing a worker replaces its processes and removing one stops them', function (): void {
    [$user, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $worker = EnvironmentWorker::factory()->for($env)->create();

    $this->actingAs($user)->put(route('environments.workers.update', [$site->slug, $env->slug, $worker->id]), [
        'form_id' => "worker-{$worker->id}",
        'name' => 'Indexer',
        'type' => 'custom',
        'command' => 'drush search-api:index --batch-size=50',
        'sleep' => 30,
        'processes' => 1,
        'enabled' => '1',
    ])->assertSessionHas('success');

    expect($worker->fresh()->commandLine())->toBe('drush search-api:index --batch-size=50')
        ->and($worker->fresh()->queues)->toBeNull()
        ->and(Action::where('type', 'workers_change')->sole()->log)->toContain('Before:');

    $this->actingAs($user)->delete(route('environments.workers.destroy', [$site->slug, $env->slug, $worker->id]))
        ->assertSessionHas('success', 'Removed "Indexer".');

    expect($env->workers()->count())->toBe(0)
        ->and($provisioner->syncs)->toBe(['sync', 'sync'])
        ->and(Action::where('type', 'workers_change')->count())->toBe(2);
});

test('saving an unchanged worker records nothing', function (): void {
    [$user, , $env] = workersSite();
    $worker = EnvironmentWorker::factory()->for($env)->create()->fresh();

    app(EnvironmentWorkerService::class)->save($env, $user, [
        'name' => 'Queue worker', 'type' => 'queue', 'queues' => 'default', 'time_limit' => 60, 'sleep' => 10, 'processes' => 1, 'enabled' => true,
    ], $worker);

    expect(Action::where('type', 'workers_change')->count())->toBe(0);
});

test('workers are validated before they are saved', function (array $input, string $field): void {
    [$user, $site, $env] = workersSite();

    $this->actingAs($user)->from(route('environments.workers', [$site->slug, $env->slug]))
        ->post(route('environments.workers.store', [$site->slug, $env->slug]), array_merge([
            'form_id' => 'new', 'name' => 'Worker', 'type' => 'queue', 'queues' => 'default', 'sleep' => 10, 'processes' => 1,
        ], $input))
        ->assertSessionHasErrors($field);

    expect($env->workers()->count())->toBe(0);
})->with([
    'queue names that would reach the shell' => [['queues' => 'default; rm -rf /'], 'queues'],
    'a missing queue' => [['queues' => ''], 'queues'],
    'an unknown type' => [['type' => 'daemon'], 'type'],
    'a multi-line command' => [['type' => 'custom', 'command' => "drush cr\nid"], 'command'],
    'an invalid schedule' => [['type' => 'schedule', 'command' => 'drush cron', 'schedule' => 'every day'], 'schedule'],
    'too many processes' => [['processes' => 11], 'processes'],
]);

test('an environment cannot run more worker processes than its limit', function (): void {
    [$user, $site, $env] = workersSite();
    EnvironmentWorker::factory()->for($env)->create(['processes' => 8]);
    EnvironmentWorker::factory()->for($env)->create(['processes' => 5, 'enabled' => false]);

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'form_id' => 'new', 'name' => 'More', 'type' => 'custom', 'command' => 'drush foo', 'sleep' => 10, 'processes' => 3,
    ])->assertSessionHasErrors(['processes' => 'This environment can run 10 worker processes in total, so this worker can use at most 2.']);

    $this->actingAs($user)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'form_id' => 'new', 'name' => 'More', 'type' => 'custom', 'command' => 'drush foo', 'sleep' => 10, 'processes' => 2,
    ])->assertSessionHasNoErrors();
});

test('agency members who cannot manage the site cannot open or change workers', function (): void {
    $owner = User::factory()->create();
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    AgencyMembership::create(['agency_id' => $agency->id, 'user_id' => $member->id, 'role' => 'member', 'joined_at' => now()]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production']);
    $worker = EnvironmentWorker::factory()->for($env)->create();

    $this->actingAs($member)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))->assertForbidden();
    $this->actingAs($member)->get(route('sites.workers.create', [$site->slug, 'env' => $env->slug]))->assertForbidden();

    $this->actingAs($member)->post(route('environments.workers.store', [$site->slug, $env->slug]), [
        'name' => 'x', 'type' => 'custom', 'command' => 'id',
    ])->assertForbidden();
    $this->actingAs($member)->delete(route('environments.workers.destroy', [$site->slug, $env->slug, $worker->id]))->assertForbidden();

    expect($env->workers()->count())->toBe(1);
});

test('people outside the site cannot see workers or touch another environment\'s', function (): void {
    [$user, $site, $env] = workersSite();
    $stranger = User::factory()->create();
    $otherWorker = EnvironmentWorker::factory()->create();

    $this->actingAs($stranger)->get(route('environments.workers', [$site->slug, $env->slug]))->assertForbidden();
    $this->actingAs($user)->delete(route('environments.workers.destroy', [$site->slug, $env->slug, $otherWorker->id]))->assertNotFound();

    expect($otherWorker->fresh())->not->toBeNull();
});

test('a successful deploy restarts the workers so they run the new code', function (): void {
    [, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    EnvironmentWorker::factory()->for($env)->create();

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($deployment->status)->toBe('success')
        ->and($provisioner->syncs)->toBe(['restart'])
        ->and($deployment->fresh()->log)->toContain('Restarting workers on the new release...');
});

test('a deploy leaves workers alone when there are none', function (): void {
    [, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    EnvironmentWorker::factory()->for($env)->schedule()->create();

    app(DeploymentService::class)->deploy($site, $env, 'main');

    expect($provisioner->syncs)->toBe([]);
});

test('due scheduled jobs on active environments are queued every minute', function (): void {
    Queue::fake();
    [, $site, $env] = workersSite();
    $due = EnvironmentWorker::factory()->for($env)->schedule('*/15 * * * *')->create();
    EnvironmentWorker::factory()->for($env)->schedule('0 3 * * *')->create();
    EnvironmentWorker::factory()->for($env)->schedule('* * * * *')->create(['enabled' => false]);
    $paused = Environment::factory()->for($site)->create(['slug' => 'dev', 'status' => 'paused']);
    EnvironmentWorker::factory()->for($paused)->schedule('* * * * *')->create();
    $this->travelTo(now()->setTime(10, 30));

    $this->artisan('lifna:run-environment-schedules')->expectsOutput('Queued 1 scheduled job(s).')->assertSuccessful();

    Queue::assertPushed(RunScheduledWorkerJob::class, 1);
    Queue::assertPushed(RunScheduledWorkerJob::class, fn (RunScheduledWorkerJob $job): bool => $job->worker->is($due));
});

test('a scheduled run executes in the environment container and keeps its result', function (): void {
    [$user, $site, $env] = workersSite();
    $provisioner = workerRecordingProvisioner(commandSucceeds: false);
    app()->instance(SiteProvisioningService::class, $provisioner);
    $worker = EnvironmentWorker::factory()->for($env)->schedule('0 3 * * *', 'drush php:script nightly.php')->create();

    RunScheduledWorkerJob::dispatchSync($worker);

    expect($provisioner->commands)->toBe(['drush php:script nightly.php'])
        ->and($worker->fresh()->last_run_ok)->toBeFalse()
        ->and($worker->fresh()->last_run_output)->toBe('drush php:script nightly.php exploded')
        ->and($worker->fresh()->last_run_at)->not->toBeNull();

    $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]))
        ->assertSee(', failed')
        ->assertSee('Drupal cron failed at')
        ->assertSee(route('sites.workers.show', [$site->slug, $worker->id]) . '#output-h', false);
    $this->actingAs($user)->get(route('sites.workers.show', [$site->slug, $worker->id]))->assertOk()
        ->assertSee('The last run failed')
        ->assertSee('data-run-output', false)
        ->assertSee('drush php:script nightly.php exploded');
});

test('a scheduled run is skipped while the previous one is still going', function (): void {
    [, , $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $worker = EnvironmentWorker::factory()->for($env)->schedule()->create();
    $lock = Cache::lock("environment-worker-schedule-{$worker->id}", 60);
    $lock->get();

    $result = app(EnvironmentWorkerService::class)->runSchedule($worker);
    $lock->release();

    expect($result['skipped'])->toBeTrue()
        ->and($provisioner->commands)->toBe([]);
});

test('a job queued before its environment stopped or it was paused does not run', function (): void {
    [, , $env] = workersSite();
    $provisioner = workerRecordingProvisioner();
    app()->instance(SiteProvisioningService::class, $provisioner);
    $worker = EnvironmentWorker::factory()->for($env)->schedule()->create(['enabled' => false]);

    $paused = app(EnvironmentWorkerService::class)->runSchedule($worker);
    $worker->update(['enabled' => true]);
    $env->update(['status' => 'stopped']);
    $stopped = app(EnvironmentWorkerService::class)->runSchedule($worker->fresh());

    expect($paused['skipped'])->toBeTrue()
        ->and($stopped['skipped'])->toBeTrue()
        ->and($provisioner->commands)->toBe([])
        ->and($worker->runs()->pluck('status')->all())->toBe(['skipped', 'skipped'])
        ->and($worker->fresh()->last_run_at)->toBeNull();
});

test('Lifna\'s own Drupal cron skips environments that schedule drush cron themselves', function (): void {
    [, $site, $env] = workersSite();
    $site->update(['status' => 'active']);
    $env->update(['drupal_installed_at' => now()]);
    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $drush = [];

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->drush[] = $command;

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }

        public function browserInstallPending(Environment $env): bool
        {
            return false;
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);
    EnvironmentWorker::factory()->for($env)->schedule('*/5 * * * *', 'drush cron')->create();

    $this->artisan('lifna:run-drupal-cron')->assertSuccessful();
    expect($provisioner->drush)->toBe([]);

    $env->workers()->update(['enabled' => false]);
    $this->artisan('lifna:run-drupal-cron')->assertSuccessful();
    expect($provisioner->drush)->toBe(['cron']);
});

test('real workers run as www-data in their own container on the environment volume, looping the command', function (): void {
    [$script, $capture] = workerFakeDocker();
    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active', 'env_vars' => ['STRIPE_KEY' => 'sk_test']]);
    $worker = EnvironmentWorker::factory()->for($env)->create(['queues' => ['mail'], 'processes' => 2, 'sleep' => 7]);
    EnvironmentWorker::factory()->for($env)->schedule()->create();

    $result = (new RealSiteProvisioningService)->syncWorkers($env);
    $runs = array_values(array_filter(workerDockerCalls($capture), fn (array $call): bool => $call[0] === 'run'));
    $first = $runs[0];
    $image = array_search('--entrypoint', $first, true);

    expect($result['success'])->toBeTrue()
        ->and($runs)->toHaveCount(2)
        ->and($first)->toContain("lifna-demo-main-worker-{$worker->id}-1", '--init', 'unless-stopped', 'www-data', "lifna-demo-main-{$site->id}-data:/var/www/html")
        ->and($first)->toContain('LIFNA_WORKER_COMMAND=drush queue:run mail --time-limit=60', 'LIFNA_WORKER_SLEEP=7', 'STRIPE_KEY=sk_test', "lifna.worker_environment_id={$env->id}")
        ->and(implode(' ', $first))->not->toContain('traefik')
        ->and($first[$image + 1])->toBe('bash')
        ->and(file_get_contents($capture))->toContain('bash -c "$LIFNA_WORKER_COMMAND"')
        ->and($runs[1])->toContain("lifna-demo-main-worker-{$worker->id}-2");

    @unlink($script);
    @unlink($capture);
});

test('real worker sync keeps unchanged workers, replaces changed ones and removes the rest', function (): void {
    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    $worker = EnvironmentWorker::factory()->for($env)->create(['processes' => 1]);

    // Learn the current hash from a first sync, then report that container as running.
    [$script, $capture] = workerFakeDocker();
    (new RealSiteProvisioningService)->syncWorkers($env);
    $hash = collect(workerDockerCalls($capture))->firstWhere(0, 'run');
    $hash = Str::after(collect($hash)->first(fn (string $arg): bool => str_starts_with($arg, 'lifna.worker_hash=')), '=');
    @unlink($script);
    @unlink($capture);

    $ps = "lifna-demo-main-worker-{$worker->id}-1\t{$hash}\trunning\t{$worker->id}\t1\nlifna-demo-main-worker-999-1\told\trunning\t999\t1\n";
    [$script, $capture] = workerFakeDocker($ps);
    $result = (new RealSiteProvisioningService)->syncWorkers($env);
    $calls = workerDockerCalls($capture);

    expect(collect($calls)->where(0, 'run'))->toHaveCount(0)
        ->and($calls)->toContain(['rm', '-f', 'lifna-demo-main-worker-999-1'])
        ->and($result['output'])->toContain('Removed lifna-demo-main-worker-999-1')
        ->and((new RealSiteProvisioningService)->workerStatuses($env))->toBe([$worker->id => [1 => 'running'], 999 => [1 => 'running']]);

    file_put_contents($capture, '');
    (new RealSiteProvisioningService)->syncWorkers($env, restart: true);
    $calls = workerDockerCalls($capture);

    expect($calls)->toContain(['rm', '-f', "lifna-demo-main-worker-{$worker->id}-1"])
        ->and(collect($calls)->where(0, 'run'))->toHaveCount(1);

    @unlink($script);
    @unlink($capture);
});

test('real worker sync removes every worker of a paused environment', function (): void {
    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'paused']);
    $worker = EnvironmentWorker::factory()->for($env)->create();
    [$script, $capture] = workerFakeDocker("lifna-demo-main-worker-{$worker->id}-1\tabc\trunning\t{$worker->id}\t1\n");

    (new RealSiteProvisioningService)->syncWorkers($env);
    $calls = workerDockerCalls($capture);

    expect($calls)->toContain(['rm', '-f', "lifna-demo-main-worker-{$worker->id}-1"])
        ->and(collect($calls)->where(0, 'run'))->toHaveCount(0);

    @unlink($script);
    @unlink($capture);
});

test('real worker logs read the last lines of only that worker\'s containers', function (): void {
    $site = Site::factory()->create(['slug' => 'demo']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);
    $worker = EnvironmentWorker::factory()->for($env)->create(['processes' => 2]);
    [$script, $capture] = workerFakeDocker("w-1\th\trunning\t{$worker->id}\t1\nw-2\th\trunning\t{$worker->id}\t2\nother\th\trunning\t999\t1\n");

    $result = (new RealSiteProvisioningService)->workerLogs($env, $worker, 50);
    $logs = array_values(array_filter(workerDockerCalls($capture), fn (array $call): bool => $call[0] === 'logs'));

    expect($logs)->toBe([['logs', '--tail', '50', 'w-1'], ['logs', '--tail', '50', 'w-2']])
        ->and($result['success'])->toBeTrue()
        ->and($result['output'])->toContain('== Process 1 ==')->toContain('== Process 2 ==');

    @unlink($script);
    @unlink($capture);
});

test('an environment cannot run Drupal cron from two scheduled jobs at once', function (): void {
    [$user, $site, $env] = workersSite();
    app()->instance(SiteProvisioningService::class, workerRecordingProvisioner());
    $hourly = EnvironmentWorker::factory()->for($env)->schedule('0 * * * *', 'vendor/bin/drush core:cron')->create(['name' => 'Hourly cron']);
    $job = ['name' => 'Drupal cron', 'type' => 'schedule', 'command' => 'drush cron', 'schedule' => '*/15 * * * *'];
    $store = route('environments.workers.store', [$site->slug, $env->slug]);

    $this->actingAs($user)->post($store, [...$job, 'enabled' => '1'])
        ->assertSessionHasErrors(['command' => '"Hourly cron" already runs Drupal cron here. Edit, pause or remove it first, so cron does not run twice.']);

    // A paused one runs nothing, but cannot be resumed beside the other.
    $this->post($store, [...$job, 'enabled' => '0'])->assertSessionHasNoErrors();
    $paused = $env->workers()->where('name', 'Drupal cron')->sole();
    $this->put(route('environments.workers.update', [$site->slug, $env->slug, $paused->id]), [...$job, 'enabled' => '1'])->assertSessionHasErrors('command');
    expect($paused->refresh()->enabled)->toBeFalse();

    // The existing job can still be changed, and another environment is not affected.
    $this->put(route('environments.workers.update', [$site->slug, $env->slug, $hourly->id]), [...$job, 'schedule' => '30 * * * *', 'enabled' => '1'])->assertSessionHasNoErrors();
    $develop = Environment::factory()->for($site)->create(['slug' => 'develop', 'name' => 'develop', 'type' => 'development', 'status' => 'active']);
    $this->post(route('environments.workers.store', [$site->slug, $develop->slug]), [...$job, 'enabled' => '1'])->assertSessionHasNoErrors();
});

test('Lifna\'s own Drupal cron carries on past an environment it cannot reach', function (): void {
    $sites = collect(['offline', 'online'])->map(function (string $slug): Site {
        $site = Site::factory()->create(['slug' => $slug, 'status' => 'active']);
        Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'drupal_installed_at' => now()]);

        return $site;
    });
    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $ran = [];

        public function runDrushCommand(Environment $env, string $command): array
        {
            if ($env->site?->slug === 'offline') {
                throw new App\Exceptions\ServerExecutionUnavailableException('The Pod is not reachable.');
            }
            $this->ran[] = $env->site?->slug;

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }

        public function browserInstallPending(Environment $env): bool
        {
            return false;
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:run-drupal-cron')->assertSuccessful();

    expect($provisioner->ran)->toBe(['online'])
        ->and(Action::where('site_id', $sites[0]->id)->where('type', 'cron')->value('status'))->toBe('failed');
});
