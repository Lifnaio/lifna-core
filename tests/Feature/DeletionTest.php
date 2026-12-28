<?php

use App\Models\DataExportRequest;
use App\Models\DeletionRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\DeletionService;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('account deletion creates a deletion request', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $service = app(DeletionService::class);
    $request = $service->requestAccountDeletion($user, 'Testing deletion');

    expect($request)->not->toBeNull();
    expect($request->type)->toBe('account');
    expect($request->status)->toBe('pending');
    expect($request->user_id)->toBe($user->id);
    expect($request->scheduled_for)->not->toBeNull();
    expect($request->scheduled_for->isFuture())->toBeTrue();
});

test('account deletion is scheduled after retention period', function (): void {
    $user = User::factory()->create();
    $service = app(DeletionService::class);
    $request = $service->requestAccountDeletion($user);

    $expectedDate = now()->addDays(config('lifna.deletion_retention_days'))->format('Y-m-d');
    expect($request->scheduled_for->format('Y-m-d'))->toBe($expectedDate);
});

test('account deletion request logs the user out', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('account.delete'), [
            'confirm' => 'DELETE MY ACCOUNT',
        ])
        ->assertRedirect(route('welcome'));

    $this->assertGuest();
});

test('site deletion request marks site as deleting', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'active']);

    $service = app(DeletionService::class);
    $service->requestSiteDeletion($user, $site, 'No longer needed');

    $site->refresh();
    expect($site->status)->toBe('deleting');

    $deletionRequest = DeletionRequest::where('deletable_type', Site::class)
        ->where('deletable_id', $site->id)
        ->first();

    expect($deletionRequest)->not->toBeNull();
    expect($deletionRequest->type)->toBe('site');
});

test('deleting a site queues the teardown instead of waiting on its servers in the request', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'status' => 'failed']);

    $this->actingAs($user)->delete(route('sites.destroy', $site->slug), ['confirm_name' => $site->name])
        ->assertRedirect(route('sites.index'))
        ->assertSessionHas('success', "Site '{$site->name}' is being deleted. It disappears from this list once its servers have removed it.");

    expect($site->fresh()->status)->toBe('deleting');
    Illuminate\Support\Facades\Queue::assertPushedOn('deletions', App\Jobs\ProcessDeletionJob::class);
});

test('expired data export files are purged', function (): void {
    $user = User::factory()->create();
    $path = storage_path('framework/testing/expired-export.sql.gz');
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, 'sensitive export');

    $export = DataExportRequest::create([
        'user_id' => $user->id,
        'type' => 'site_db',
        'status' => 'ready',
        'file_path' => $path,
        'expires_at' => now()->subHour(),
        'download_token' => 'expired-export-token',
    ]);

    $this->artisan('lifna:expire-exports')
        ->expectsOutput('Expired 1 data export(s).')
        ->assertExitCode(0);

    expect(file_exists($path))->toBeFalse();
    expect($export->fresh()->status)->toBe('expired');
});
