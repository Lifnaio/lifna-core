<?php

declare(strict_types=1);

use App\Jobs\ProcessDeletionJob;
use App\Models\DeletionRequest;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\DeletionService;
use App\Services\Infrastructure\PodHostService;
use App\Services\MockSiteProvisioningService;
use App\Services\PodEnrolmentService;
use App\Services\PodJobRunner;
use App\Services\PodJobService;
use App\Services\RoutingSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Storage::fake('s3');
    config(['lifna.pod.enabled' => true, 'lifna.docker.enabled' => false]);
    $this->runner = new class(app(PodJobService::class)) extends PodJobRunner
    {
        /** @var list<array<string, mixed>> */
        public array $calls = [];

        /** @var list<string> servers that take a job and never finish it */
        public array $silent = [];

        /** Containers whose removal fails, wherever they run. */
        public ?string $stuck = null;

        public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
        {
            $this->calls[] = ['server' => $server->slug, ...$params];
            $ok = ! in_array($server->slug, $this->silent, true) && ! in_array($this->stuck, $params['containers'] ?? [], true);

            return ['success' => $ok, 'result' => [], 'error' => $ok ? null : 'The Pod did not finish in time.', 'job' => new PodJob(['job_id' => 'test', 'operation' => $operation])];
        }
    };
    app()->instance(PodJobRunner::class, $this->runner);
    app()->bind(SiteProvisioningService::class, fn (): SiteProvisioningService => RoutingSiteProvisioningService::wrap(new MockSiteProvisioningService));
});

function siteOnServer(array $server = [], ?User $owner = null): Site
{
    $pod = Server::factory()->create(['slug' => 'pod-1', 'name' => 'Pod one', 'capabilities' => ['resources.remove@1'], ...$server]);
    $site = Site::factory()->create(['slug' => 'acme', 'name' => 'Acme', 'status' => 'active', 'user_id' => ($owner ?? User::factory()->create())->id]);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'server_id' => $pod->id, 'server_path' => 'lifna-acme-original-data']);
    Storage::disk('s3')->put('lifna-backups/acme/main/1/db/db.enc', 'sealed');
    $site->backups()->create(['environment_id' => $env->id, 'type' => 'automated', 'status' => 'complete', 'storage_disk' => 's3', 'offsite_paths' => ['db' => 'lifna-backups/acme/main/1/db/db.enc']]);

    return $site;
}

function deleteSite(Site $site): DeletionRequest
{
    $service = app(DeletionService::class);
    $request = $service->requestSiteDeletion($site->user, $site);
    $service->processSiteDeletion($request);

    return $request->fresh();
}

test('a site stays, with its backups, while its server is offline, and goes once the server is back', function (): void {
    $site = siteOnServer(['status' => 'offline']);

    $request = deleteSite($site);

    expect($request->isWaiting())->toBeTrue()
        ->and($request->waiting_reason)->toBe("Pod one is offline, so the site's files and database may still be on it.")
        ->and($site->fresh()->status)->toBe('deleting')
        ->and($site->environments()->count())->toBe(1)
        ->and($this->runner->calls)->toBe([]);
    Storage::disk('s3')->assertExists('lifna-backups/acme/main/1/db/db.enc');

    Server::where('slug', 'pod-1')->update(['status' => 'active']);
    $this->travel(1)->hours();
    $this->artisan('lifna:process-deletions --waiting')->expectsOutput('Queued 1 waiting deletion(s).')->assertSuccessful();

    expect($request->fresh()->status)->toBe('completed')
        ->and($request->fresh()->waiting_reason)->toBeNull()
        ->and(Site::withTrashed()->find($site->id))->toBeNull();
    Storage::disk('s3')->assertMissing('lifna-backups/acme/main/1/db/db.enc');
});

test('a server that takes the job but never finishes holds the deletion up, and the next try names the same volume', function (): void {
    $site = siteOnServer();
    $this->runner->silent = ['pod-1'];

    $request = deleteSite($site);

    expect($request->isWaiting())->toBeTrue()
        ->and($request->waiting_reason)->toContain('Pod one has not confirmed that it removed the site')
        ->and(Site::find($site->id))->not->toBeNull();

    $this->runner->silent = [];
    $this->runner->calls = [];
    app(DeletionService::class)->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('completed')
        ->and($this->runner->calls[0]['volumes'])->toContain('lifna-acme-original-data');
});

test('a database the server did not remove holds the deletion up too', function (): void {
    $site = siteOnServer();
    $this->runner->stuck = 'lifna-acme-db';

    $request = deleteSite($site);

    expect($request->isWaiting())->toBeTrue()
        ->and($request->waiting_reason)->toContain("site's database")
        ->and(Site::find($site->id))->not->toBeNull();
});

test('the servers that answer are cleared while another one is offline', function (): void {
    $site = siteOnServer(['status' => 'offline']);
    $other = Server::factory()->create(['slug' => 'pod-2', 'capabilities' => ['resources.remove@1']]);
    $staging = Environment::factory()->for($site)->create(['slug' => 'staging', 'server_id' => $other->id]);

    $request = deleteSite($site);

    expect($request->isWaiting())->toBeTrue()
        ->and(array_column($this->runner->calls, 'server'))->toBe(['pod-2'])
        ->and($staging->fresh()->trashed())->toBeTrue();
});

test('a waiting deletion is tried once an hour, and asking again reuses it', function (): void {
    Queue::fake();
    $site = siteOnServer(['status' => 'offline']);
    $request = deleteSite($site);

    $this->artisan('lifna:process-deletions')->assertSuccessful();
    $this->artisan('lifna:process-deletions --waiting')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travel(1)->hours();
    $this->artisan('lifna:process-deletions --waiting')->assertSuccessful();
    $this->artisan('lifna:process-deletions --waiting')->assertSuccessful();
    Queue::assertPushedOn('deletions', ProcessDeletionJob::class);
    Queue::assertCount(1);

    $this->actingAs($site->user)->delete(route('sites.destroy', $site->slug), ['confirm_name' => $site->name])->assertRedirect(route('sites.index'));
    expect(DeletionRequest::count())->toBe(1)->and($request->fresh()->isWaiting())->toBeTrue();
    Queue::assertCount(2);
});

test('removing a server that is gone for good lets the deletion finish and records what was left', function (): void {
    $site = siteOnServer(['status' => 'offline', 'provider' => 'manual']);
    $request = deleteSite($site);

    app(PodHostService::class)->destroy(Server::firstWhere('slug', 'pod-1'));
    app(DeletionService::class)->processSiteDeletion($request);

    expect($request->fresh()->status)->toBe('completed')
        ->and($request->fresh()->processing_log)->toContain('Server Pod one is disconnected from Lifna, so anything of')
        ->and($this->runner->calls)->toBe([])
        ->and(Site::withTrashed()->find($site->id))->toBeNull();
});

test('a site on a server revoked earlier can still be deleted', function (): void {
    $site = siteOnServer();
    app(PodEnrolmentService::class)->revoke(Server::firstWhere('slug', 'pod-1'));

    expect(deleteSite($site)->status)->toBe('completed');
});

test('an account waits with its site, and is deleted once the server is back', function (): void {
    $user = User::factory()->create(['email' => 'owner@acme.example']);
    siteOnServer(['status' => 'offline'], $user);
    $service = app(DeletionService::class);
    $request = $service->requestAccountDeletion($user);

    $service->processAccountDeletion($request);

    expect($request->fresh()->isWaiting())->toBeTrue()
        ->and($request->fresh()->waiting_reason)->toStartWith('Acme: Pod one is offline')
        ->and($user->fresh()->email)->toBe('owner@acme.example');

    Server::where('slug', 'pod-1')->update(['status' => 'active']);
    $service->processAccountDeletion($request);

    expect(User::withTrashed()->find($user->id))->toBeNull();
});

test('the owner and an admin see that the site is not deleted yet', function (): void {
    $user = User::factory()->create();
    $site = siteOnServer(['status' => 'offline', 'user_id' => $user->id], $user);
    $site->update(['hosting' => 'dedicated', 'server_id' => Server::firstWhere('slug', 'pod-1')->id]);
    deleteSite($site);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('This site is not deleted yet')->assertSee('Pod one is offline')->assertSee('remove it from Lifna');
    $this->actingAs($user)->get(route('sites.index'))->assertOk()->assertSee('Deletion waiting for a server');

    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');
    $this->actingAs($admin)->get(route('admin.sites'))->assertOk()->assertSee('Not deleted yet. Pod one is offline');
});
