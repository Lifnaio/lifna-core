<?php

use App\Models\DeletionRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\DeletionService;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('account deletion creates a deletion request', function () {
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

test('account deletion is scheduled after retention period', function () {
    $user = User::factory()->create();
    $service = app(DeletionService::class);
    $request = $service->requestAccountDeletion($user);

    $expectedDate = now()->addDays(config('lifna.deletion_retention_days'))->format('Y-m-d');
    expect($request->scheduled_for->format('Y-m-d'))->toBe($expectedDate);
});

test('site deletion request marks site as deleting', function () {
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
