<?php

declare(strict_types=1);

use App\Jobs\CheckEnvironmentHealthJob;
use App\Jobs\RunDrupalCronJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config(['queue.default' => 'database']);
    $this->provisioner = new class extends MockSiteProvisioningService
    {
        public array $calls = [];

        public function runHealthCheck(Environment $env): array
        {
            $this->calls[] = "health {$env->id}";

            return ['success' => true, 'http_status' => 200, 'drush_status' => true, 'message' => 'ok'];
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->calls[] = "{$command} {$env->id}";

            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $this->provisioner);
    $pod = Server::factory()->create();
    $this->envs = Environment::factory()->count(2)->create(['status' => 'active', 'server_id' => $pod->id, 'drupal_installed_at' => now()->subDay()]);
});

function workUsageQueue(): void
{
    // The worker shares this process with every test before it, so its usual 128 MB limit would stop it after one job.
    Artisan::call('queue:work', ['--queue' => 'usage', '--stop-when-empty' => true, '--memory' => 2048]);
}

test('the scheduled command only queues its work, for the worker that takes backups first', function (string $command): void {
    $this->artisan($command)->assertSuccessful();

    expect($this->provisioner->calls)->toBe([])
        ->and(Action::where('type', 'cron')->count())->toBe(0)
        ->and(DB::table('jobs')->pluck('queue')->all())->toBe(['usage', 'usage']);
})->with(['lifna:check-environment-health', 'lifna:run-drupal-cron']);

test('an environment never has two of the same job waiting, and can be queued again once its job is done', function (string $command, string $call): void {
    $this->artisan($command);
    $this->artisan($command);
    expect(DB::table('jobs')->count())->toBe(2);

    workUsageQueue();
    expect($this->provisioner->calls)->toBe($this->envs->map(fn (Environment $env): string => "{$call} {$env->id}")->all())
        ->and(DB::table('jobs')->count())->toBe(0);

    $this->artisan($command);
    expect(DB::table('jobs')->count())->toBe(2);
})->with([
    'health' => ['lifna:check-environment-health', 'health'],
    'cron' => ['lifna:run-drupal-cron', 'cron'],
]);

test('a job does nothing for an environment that stopped being active while it waited', function (string $job): void {
    $env = $this->envs->first();
    $job::dispatch($env)->onQueue('usage');
    $env->update(['status' => 'paused']);

    workUsageQueue();

    expect($this->provisioner->calls)->toBe([])->and(Action::count())->toBe(0);
})->with([CheckEnvironmentHealthJob::class, RunDrupalCronJob::class]);

test('each job outlives its waits on a Pod and ends before the queue would hand it out again', function (string $job): void {
    $job = new $job($this->envs->first());

    expect($job->timeout)->toBeGreaterThan(480)
        ->toBeLessThan(config()->integer('queue.connections.redis.retry_after'))
        ->and($job->uniqueFor)->toBeGreaterThan(config()->integer('queue.connections.redis.retry_after'));
})->with([CheckEnvironmentHealthJob::class, RunDrupalCronJob::class]);
