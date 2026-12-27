<?php

use App\Jobs\DeployEnvironmentJob;
use App\Jobs\ReleaseDeploymentQueueJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\DeploymentService;
use App\Services\MockSiteProvisioningService;
use App\Services\OperationHeartbeat;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\SiteProvisioningService;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/** @return array{User, Site, Environment, Action, Deployment} */
function runningDeploy(array $metadata = [], array $action = []): array
{
    Notification::fake();
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['status' => 'deploying', 'health_ok' => true, 'health_message' => 'OK']);
    $deployment = Deployment::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'status' => 'pending', 'trigger' => 'manual', 'started_at' => now(), 'steps' => []]);
    $record = app(ActionRecorder::class)->start('deploy', $site, $env, $user, 'Deploy main');
    $record->update(['metadata' => ['deployment_id' => $deployment->id, ...$metadata], ...$action]);

    return [$user, $site, $env, $record, $deployment];
}

/** @param  Closure(list<string>): void  $onGit */
function provisionerWatchingGit(Closure $onGit): object
{
    $provisioner = new class($onGit) extends MockSiteProvisioningService
    {
        /** @var list<string> */
        public array $git = [];

        public function __construct(private readonly Closure $onGit) {}

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->git[] = $args[0];
            ($this->onGit)($args);

            return $args[0] === 'show'
                ? ['success' => true, 'output' => '{"packages": []}', 'exit_code' => 0]
                : ['success' => true, 'output' => 'abc', 'exit_code' => 0];
        }

        public function runtimePhpVersion(Environment $env): string
        {
            return '8.4.1';
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    return $provisioner;
}

test('both deploy jobs get the same time limit and are never run twice', function (): void {
    $env = Environment::factory()->create();
    $release = new ReleaseDeploymentQueueJob($env);
    $deploy = new DeployEnvironmentJob($env->site, $env, 'main');

    expect($release->timeout)->toBe($deploy->timeout)->and($release->tries)->toBe(1)->and($deploy->tries)->toBe(1);
});

test('a deploy whose worker died before changing the site starts again', function (): void {
    [$user, $site, $env, $action, $deployment] = runningDeploy(action: ['heartbeat_at' => now()->subMinutes(3)]);
    $deployment->update(['commit_hash' => 'abc', 'triggered_by' => $user->id]);
    Queue::fake();

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('pending')
        ->and($action->fresh()->message)->toContain('Starting again')
        ->and($deployment->fresh()->status)->toBe('cancelled');
    Notification::assertNothingSent();
    $job = Queue::pushed(DeployEnvironmentJob::class)->sole();
    $job->handle(app(DeploymentService::class));

    $again = Deployment::latest('id')->first();
    expect($again->id)->not->toBe($deployment->id)
        ->and($again->status)->toBe('success')
        ->and($again->commit_hash)->toBe('abc')
        ->and($again->triggered_by)->toBe($user->id)
        ->and($action->fresh()->status)->toBe('success')
        ->and($env->fresh()->status)->toBe('active');
});

test('a deploy whose worker died during the health check is finished by another', function (): void {
    [$user, $site, $env] = runningDeploy();
    Action::query()->delete();
    Deployment::query()->delete();
    $provisioner = new class extends MockSiteProvisioningService
    {
        public bool $killed = true;

        /** @var list<Collection<int, stdClass>> What a worker killed during the health check leaves in the database. */
        public array $left = [];

        /** @var list<string> */
        public array $drush = [];

        public function runHealthCheck(Environment $env): array
        {
            if ($this->killed) {
                DB::table('actions')->update(['heartbeat_at' => now()->subMinutes(3)]);
                $this->left = [DB::table('actions')->get(), DB::table('deployments')->get(), DB::table('environments')->get()];
            }

            return parent::runHealthCheck($env);
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->drush[] = $command;

            return parent::runDrushCommand($env, $command);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);
    app(DeploymentService::class)->deploy($site, $env, 'main', $user, commitHash: 'abc');
    foreach (['actions', 'deployments', 'environments'] as $i => $table) {
        $provisioner->left[$i]->each(fn (object $row) => DB::table($table)->where('id', $row->id)->update((array) $row));
    }
    $provisioner->killed = false;
    $provisioner->drush = [];
    $action = Action::where('type', 'deploy')->sole();
    expect($action->status)->toBe('running')->and(Deployment::sole()->status)->toBe('pending');

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    $deployment = Deployment::sole();
    expect($deployment->status)->toBe('success')
        ->and(collect($deployment->steps)->pluck('step')->all())->toContain('drush_updb', 'health_check')
        ->and($action->fresh()->status)->toBe('success')
        ->and($env->fresh()->status)->toBe('active')
        ->and($provisioner->drush)->not->toContain('updb -y');
    Notification::assertNothingSent();
});

test('a deploy waits for the Pod to finish the step its dead worker started', function (): void {
    [, , $env, $action, $deployment] = runningDeploy(action: ['heartbeat_at' => now()->subMinutes(3)]);
    $pod = Server::factory()->create(['capabilities' => ['git.fetch@1']]);
    $env->update(['server_id' => $pod->id]);
    app(PodJobService::class)->dispatch($pod, 'git.fetch', [], $env->fresh())->update(['status' => 'running', 'lease_expires_at' => now()->addMinute()]);
    Queue::fake();

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    Queue::assertNothingPushed();
    expect($action->fresh()->status)->toBe('running')->and($deployment->fresh()->status)->toBe('pending');

    PodJob::query()->update(['status' => 'succeeded']);
    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    Queue::assertPushedOn('deployments', DeployEnvironmentJob::class);
});

test('a deploy that keeps losing its worker stops and asks', function (): void {
    [, , $env, $action, $deployment] = runningDeploy(['resumes' => 2], ['heartbeat_at' => now()->subMinutes(3)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->message)->toContain('Nothing on the site was changed')
        ->and($deployment->fresh()->status)->toBe('failed')
        ->and($env->fresh()->status)->toBe('active')
        ->and($env->fresh()->health_ok)->toBeTrue();
});

test('the dead worker\'s job coming back does not close the deploy that replaced it', function (): void {
    [$user, $site, $env, $action] = runningDeploy(['resumes' => 1]);

    (new DeployEnvironmentJob($site, $env, 'main', $user, 'manual', $action->id))->failed(new MaxAttemptsExceededException('attempted too many times'));

    expect($action->fresh()->status)->toBe('running');
});

test('a worker that comes back after its deploy was taken over changes nothing', function (): void {
    [$user, $site, $env, $action] = runningDeploy();
    $site->update(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $provisioner = provisionerWatchingGit(function (array $args) use ($action): void {
        if ($args[0] === 'fetch') {
            $current = $action->fresh();
            $current->update(['status' => 'pending', 'metadata' => [...$current->metadata, 'resumes' => 1]]);
        }
    });

    app(DeploymentService::class)->deploy($site, $env, 'main', $user, actionId: $action->id);

    expect($provisioner->git)->not->toContain('reset')->and($action->fresh()->status)->toBe('pending');
});

test('a deploy whose worker died while changing the site says to check it', function (): void {
    [, , $env, $action] = runningDeploy(['changing_site' => true], ['heartbeat_at' => now()->subMinutes(3)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->message)->toContain('already started changing the site')
        ->and($env->fresh()->status)->toBe('failed');
});

test('a deploy with a fresh heartbeat or none is left running', function (?int $secondsAgo): void {
    [, , , $action, $deployment] = runningDeploy(action: ['heartbeat_at' => $secondsAgo === null ? null : now()->subSeconds($secondsAgo)]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($action->fresh()->status)->toBe('running')->and($deployment->fresh()->status)->toBe('pending');
})->with([30, null]);

test('a deployment left open by a closed deploy is closed too', function (): void {
    [, , , $action, $deployment] = runningDeploy(action: ['status' => 'cancelled']);
    $deployment->update(['started_at' => now()->subHour()]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);

    expect($deployment->fresh()->status)->toBe('cancelled');
});

test('waiting on a Pod beats for the running deploy and rests afterwards', function (): void {
    [, , $env, $action] = runningDeploy();
    $pod = Server::factory()->create(['capabilities' => ['git.fetch@1']]);
    $env->update(['server_id' => $pod->id]);
    $seen = null;
    Sleep::fake();
    Sleep::whenFakingSleep(function () use (&$seen, $action): void {
        $seen = $action->fresh()->heartbeat_at;
        PodJob::query()->update(['status' => 'succeeded']);
    });

    app(OperationHeartbeat::class)->during($action, fn () => app(PodJobRunner::class)->run($pod, 'git.fetch', [], $env->fresh()));

    expect($seen)->not->toBeNull()->and($action->fresh()->heartbeat_at)->toBeNull();
});

test('a job stopped at its time limit closes its deploy', function (): void {
    [, , $env, $action, $deployment] = runningDeploy();

    (new ReleaseDeploymentQueueJob($env, null, $action->id))->failed(new TimeoutExceededException('timed out'));

    expect($action->fresh()->message)->toContain('ran out of time')->and($deployment->fresh()->status)->toBe('failed');
});

test('a job handed out again after its deploy was cancelled does not release newer changes', function (): void {
    [, $site, $env, $action] = runningDeploy(action: ['status' => 'cancelled']);
    $env->update(['deploy_mode' => 'manual']);
    $queued = app(DeploymentService::class)->deploy($site, $env, 'main', null, 'auto');

    (new ReleaseDeploymentQueueJob($env, null, $action->id))->handle(app(DeploymentService::class));
    (new DeployEnvironmentJob($site, $env, 'main', actionId: $action->id))->handle(app(DeploymentService::class));

    expect($queued->fresh()->status)->toBe('queued')->and(Deployment::count())->toBe(2);
});

test('cancelling during the checks stops the deploy before the code changes', function (): void {
    Notification::fake();
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $env = Environment::factory()->for($site)->create(['branch' => 'main']);
    $provisioner = provisionerWatchingGit(function (array $args) use ($user, $site): void {
        if ($args[0] === 'fetch') {
            $action = Action::where('type', 'deploy')->sole();
            $this->actingAs($user)->post(route('actions.cancel', [$site->slug, $action->id]))->assertSessionHas('success');
        }
    });

    $deployment = app(DeploymentService::class)->deploy($site, $env, 'main', $user);

    expect($deployment->status)->toBe('cancelled')
        ->and($provisioner->git)->toBe(['rev-parse', 'fetch'])
        ->and(Action::where('type', 'deploy')->sole()->status)->toBe('cancelled');
});

test('a deploy that has started changing the site refuses to be cancelled', function (): void {
    Notification::fake();
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $env = Environment::factory()->for($site)->create(['branch' => 'main']);
    provisionerWatchingGit(function (array $args) use ($user, $site): void {
        if ($args[0] === 'reset') {
            $action = Action::where('type', 'deploy')->sole();
            $this->actingAs($user)->post(route('actions.cancel', [$site->slug, $action->id]))->assertSessionHas('error');
        }
    });

    expect(app(DeploymentService::class)->deploy($site, $env, 'main', $user)->status)->toBe('success');
});

test('cancelling ends the fetch the deploy is waiting on, and nothing else', function (): void {
    [$user, $site, $env, $action] = runningDeploy();
    $pod = Server::factory()->create(['capabilities' => ['git.fetch@1', 'environment.backup@1']]);
    $env->update(['server_id' => $pod->id]);
    $fetch = app(PodJobService::class)->dispatch($pod, 'git.fetch', [], $env->fresh());
    $backup = app(PodJobService::class)->dispatch($pod, 'environment.backup', [], $env->fresh());

    $this->actingAs($user)->post(route('actions.cancel', [$site->slug, $action->id]))->assertSessionHas('success');

    expect($fetch->fresh()->status)->toBe('cancelled')->and($backup->fresh()->status)->toBe('queued');
});
