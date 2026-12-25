<?php

declare(strict_types=1);

use App\Jobs\CollectUsageJob;
use App\Jobs\RestartEnvironmentJob;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\QueueBacklog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

function queueAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

test('queue status lists taken and waiting jobs and what each pod is running, and changes nothing', function (): void {
    config(['queue.default' => 'database']);
    $this->freezeSecond();
    $pod = Server::factory()->create(['slug' => 'pod-1']);
    $env = Environment::factory()->for(Site::factory()->create(['slug' => 'acme']))->create(['slug' => 'main', 'server_id' => $pod->id]);
    $job = fn (string $queue, string $class, ?int $takenAt, string $command = ''): array => [
        'queue' => $queue, 'payload' => json_encode(['displayName' => "App\\Jobs\\{$class}", 'data' => ['command' => $command]]), 'attempts' => 0,
        'reserved_at' => $takenAt, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp(),
    ];
    DB::table('jobs')->insert([
        $job('default', 'RunScheduledWorkerJob', now()->subSeconds(200)->getTimestamp()),
        $job('provisioning', 'RestartEnvironmentJob', null, serialize(new RestartEnvironmentJob($env->id, 1, 'Restarted.', 'secret-in-the-job'))),
        $job('usage', 'CollectUsageJob', null, serialize(new CollectUsageJob($env->site))),
    ]);
    PodJob::create(['job_id' => 'one', 'server_id' => $pod->id, 'environment_id' => $env->id, 'operation' => 'environment.backup', 'operation_version' => 1, 'params' => [], 'idempotency_key' => 'one', 'status' => 'running', 'timeout_seconds' => 900, 'expires_at' => now()->addHour()]);
    $before = DB::table('jobs')->get()->toArray();

    expect(Artisan::call('lifna:queue-status'))->toBe(0);
    $output = Artisan::output();

    expect($output)->toContain('Taken by a worker: 1')
        ->toMatch('/default\s+\| RunScheduledWorkerJob \|\s+\| 0\s+\| [\d:]+\s+\| 3m 20s/')
        ->toContain('Waiting: 2')
        ->toMatch('/provisioning\s+\| RestartEnvironmentJob \| acme\/main/')
        ->toMatch('/usage\s+\| CollectUsageJob\s+\| acme /')
        ->not->toContain('secret-in-the-job')
        ->toMatch('/pod-1 \| environment.backup \| acme\/main\s+\| running/');
    expect(DB::table('jobs')->get()->toArray())->toEqual($before);
});

test('only jobs a worker takes first count as ahead of an action', function (): void {
    config(['queue.default' => 'database', 'lifna.worker_queues' => 'provisioning,deployments,default']);
    foreach (['provisioning', 'deployments', 'default', 'default'] as $queue) {
        DB::table('jobs')->insert(['queue' => $queue, 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()]);
    }

    expect(app(QueueBacklog::class)->counts('restart')['waiting'])->toBe(1)
        ->and(app(QueueBacklog::class)->counts('deploy')['waiting'])->toBe(2)
        ->and(app(QueueBacklog::class)->counts('sync')['waiting'])->toBe(4);
});

test('admins can see the queue and what each pod is running, and nobody else can', function (): void {
    config(['queue.default' => 'database']);
    $env = Environment::factory()->for(Site::factory()->create(['slug' => 'acme']))->create(['slug' => 'main']);
    DB::table('jobs')->insert([
        ['queue' => 'provisioning', 'payload' => json_encode(['displayName' => RestartEnvironmentJob::class, 'data' => ['command' => serialize(new RestartEnvironmentJob($env->id, 1, 'a', 'b'))]]), 'attempts' => 1, 'reserved_at' => now()->subMinutes(5)->getTimestamp(), 'available_at' => now()->getTimestamp(), 'created_at' => now()->getTimestamp()],
    ]);

    $this->actingAs(User::factory()->create())->get(route('admin.queue'))->assertForbidden();
    $this->actingAs(queueAdmin())->get(route('admin.queue'))->assertOk()
        ->assertSee('Restart environment')->assertSee('acme/main')->assertSee('No jobs are waiting');
});

test('the queue page says so when the queue cannot be read', function (): void {
    config(['queue.default' => 'sync']);

    $this->actingAs(queueAdmin())->get(route('admin.queue'))->assertOk()->assertSee('The queue can’t be read');
});
