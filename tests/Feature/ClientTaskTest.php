<?php

use App\Jobs\CreateEnvironmentJob;
use App\Models\Action;
use App\Models\Agency;
use App\Models\ClientTask;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config(['lifna.features.client_access' => true]);
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    config(['lifna.features.site_tasks' => true]);
});

test('agency owner can create a client task with a draft preview environment', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'slug' => 'client-site',
        'git_default_branch' => 'main',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);

    $this->actingAs($owner)
        ->post(route('agency.tasks.store'), [
            'site_id' => $site->id,
            'title' => 'Add donation form',
            'prompt' => 'Create a donation form and thank-you journey.',
            'client_can_approve' => '1',
        ])
        ->assertRedirect(route('agency.tasks.index'))
        ->assertSessionHas('success');

    $task = ClientTask::first();
    $env = $task->environment;

    expect($task->title)->toBe('Add donation form');
    expect($task->client_can_approve)->toBeTrue();
    expect($task->status)->toBe('current');
    expect($env->type)->toBe('preview');
    expect($env->status)->toBe('draft');
    expect($env->branch)->toStartWith('client-task/' . $task->id . '-add-donation-form');
    expect($site->fresh()->preview_env_count)->toBe(1);
});

test('agency tasks page shows current and archived task tabs', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);

    ClientTask::factory()->for($agency)->for($site)->create(['title' => 'Current homepage task']);
    ClientTask::factory()->for($agency)->for($site)->create([
        'title' => 'Archived footer task',
        'status' => 'archived',
        'archived_at' => now(),
    ]);

    $this->actingAs($owner)
        ->get(route('agency.tasks.index'))
        ->assertOk()
        ->assertSee('Client tasks')
        ->assertSee('Current homepage task')
        ->assertSee('Tasks')
        ->assertDontSee('Archived footer task');

    $this->actingAs($owner)
        ->get(route('agency.tasks.index', ['tab' => 'archived']))
        ->assertOk()
        ->assertSee('Archived footer task');
});

test('site owner sees tasks in the project navigation', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->create(['user_id' => $owner->id, 'slug' => 'settle-railway']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);

    $this->actingAs($owner)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Tasks');

    $this->actingAs($owner)
        ->get(route('sites.tasks.index', $site->slug))
        ->assertOk()
        ->assertSee('Task title')
        ->assertSee('Client prompt')
        ->assertDontSee('Link an agency first');
});

test('site owner can create a client task from the project tasks page', function (): void {
    $client = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->create([
        'user_id' => $client->id,
        'agency_id' => null,
        'slug' => 'settle-railway',
        'git_default_branch' => 'main',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);

    $this->actingAs($client)
        ->post(route('sites.tasks.store', $site->slug), [
            'title' => 'Fix slow checkout',
            'prompt' => 'We found a bottleneck in custom code causing checkout to be slow.',
            'client_can_approve' => '1',
        ])
        ->assertRedirect(route('sites.tasks.index', $site->slug))
        ->assertSessionHas('success');

    $task = ClientTask::first();

    expect($task->agency_id)->toBeNull();
    expect($task->site_id)->toBe($site->id);
    expect($task->created_by)->toBe($client->id);
    expect($task->environment->status)->toBe('draft');
});

test('spinning up a task draft environment queues provisioning', function (): void {
    Queue::fake();

    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $site = Site::factory()->create(['user_id' => $owner->id, 'agency_id' => $agency->id]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'client-task-1-form',
        'type' => 'preview',
        'status' => 'draft',
        'branch' => 'client-task/1-form',
    ]);
    $task = ClientTask::factory()->for($agency)->for($site)->create([
        'environment_id' => $env->id,
    ]);

    $this->actingAs($owner)
        ->post(route('agency.tasks.spin-up', $task))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($env->fresh()->status)->toBe('provisioning');
    expect(Action::where('type', 'provision')->where('environment_id', $env->id)->exists())->toBeTrue();
    Queue::assertPushed(CreateEnvironmentJob::class);
});

test('agency approval merges the task branch and deploys production', function (): void {
    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'agency_id' => $agency->id,
        'git_default_branch' => 'main',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'client-task-1-form',
        'type' => 'preview',
        'status' => 'active',
        'branch' => 'client-task/1-form',
    ]);
    $task = ClientTask::factory()->for($agency)->for($site)->create([
        'environment_id' => $env->id,
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public array $merges = [];

        public function mergeBranch(Site $site, string $from, string $into): bool
        {
            $this->merges[] = [$site->id, $from, $into];

            return true;
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($owner)
        ->post(route('agency.tasks.approve', $task))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($task->fresh()->status)->toBe('approved');
    expect($task->fresh()->approved_by)->toBe($owner->id);
    expect($provisioner->merges)->toBe([[$site->id, 'client-task/1-form', 'main']]);
    expect(Deployment::where('site_id', $site->id)->where('trigger', 'client_task')->exists())->toBeTrue();
});

test('site owner can approve a client-pay task directly', function (): void {
    $agencyOwner = User::factory()->create(['account_type' => 'agency']);
    $client = User::factory()->create(['account_type' => 'customer']);
    $client->assignRole('customer');
    $agency = Agency::factory()->create(['owner_id' => $agencyOwner->id]);
    $site = Site::factory()->create([
        'user_id' => $client->id,
        'agency_id' => $agency->id,
        'git_default_branch' => 'main',
        'billing_status' => 'active',
    ]);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'client-task-1-copy',
        'type' => 'preview',
        'status' => 'active',
        'branch' => 'client-task/1-copy',
    ]);
    $task = ClientTask::factory()->for($agency)->for($site)->create([
        'environment_id' => $env->id,
        'client_can_approve' => true,
    ]);

    $this->actingAs($client)
        ->post(route('client-tasks.approve', $task))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($task->fresh()->approved_by)->toBe($client->id);
    expect($task->fresh()->status)->toBe('approved');
});

test('site tasks page and nav link are hidden when the feature is off', function (): void {
    config(['lifna.features.site_tasks' => false]);
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->create(['user_id' => $owner->id, 'slug' => 'settle-railway']);
    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'is_primary' => true,
    ]);

    $this->actingAs($owner)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertDontSee(route('sites.tasks.index', $site->slug));

    $this->actingAs($owner)
        ->get(route('sites.tasks.index', $site->slug))
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('sites.tasks.store', $site->slug), [
            'title' => 'Fix slow checkout',
            'prompt' => 'We found a bottleneck in custom code causing checkout to be slow.',
        ])
        ->assertNotFound();

    expect(ClientTask::count())->toBe(0);
});

test('site tasks feature is off by default', function (): void {
    $config = require base_path('config/lifna.php');

    expect($config['features']['site_tasks'])->toBeFalse();
});
