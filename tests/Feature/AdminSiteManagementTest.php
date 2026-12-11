<?php

use App\Models\DeletionRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

function adminSiteManager(): User
{
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

test('admin sites screen shows system health and usage', function (): void {
    $admin = adminSiteManager();
    $owner = User::factory()->create(['name' => 'Ops Customer', 'email' => 'ops@example.com']);
    $site = Site::factory()->create([
        'user_id' => $owner->id,
        'name' => 'Ops Drupal',
        'slug' => 'ops-drupal',
        'billing_status' => 'active',
    ]);

    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Production',
        'slug' => 'main',
        'health_ok' => true,
        'last_health_check_at' => now()->subMinutes(15),
    ]);
    Environment::factory()->create([
        'site_id' => $site->id,
        'name' => 'Preview',
        'slug' => 'preview',
        'status' => 'failed',
        'health_ok' => false,
        'health_message' => 'Container failed health check.',
    ]);
    $site->usageRecords()->create([
        'period' => now()->format('Y-m'),
        'visits' => 1234,
        'db_size_bytes' => 25 * 1024 * 1024,
        'files_size_bytes' => 75 * 1024 * 1024,
        'bandwidth_bytes' => 1024 * 1024 * 1024,
        'storage_warning' => true,
        'recorded_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.sites'))
        ->assertOk()
        ->assertSee('System-wide site inventory, health, and usage.')
        ->assertSee('Ops Drupal')
        ->assertSee('ops@example.com')
        ->assertSee('1/2 healthy')
        ->assertSee('Container failed health check.')
        ->assertSee('100 MB')
        ->assertSee('1,234 visits')
        ->assertSee('Warning');
});

test('admin can delete a site from the system view', function (): void {
    $admin = adminSiteManager();
    $site = Site::factory()->create([
        'name' => 'Delete Site',
        'slug' => 'delete-site',
    ]);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($admin)
        ->get(route('admin.sites'))
        ->assertOk()
        ->assertSee(route('admin.sites.confirm-delete', $site), false)
        ->assertDontSee('method="POST" action="' . route('admin.sites.destroy', $site) . '"', false);

    $this->actingAs($admin)
        ->get(route('admin.sites.confirm-delete', $site))
        ->assertOk()
        ->assertSee('Delete Delete Site')
        ->assertSee('This site has 1 environment.')
        ->assertSee('I understand this will delete the site and tear down all hosted environments.');

    $this->actingAs($admin)
        ->delete(route('admin.sites.destroy', $site), [
            'confirm' => 'DELETE SITE',
        ])
        ->assertSessionHasErrors('delete_environments');

    expect(Site::whereKey($site->id)->exists())->toBeTrue();

    $this->actingAs($admin)
        ->delete(route('admin.sites.destroy', $site), [
            'confirm' => 'DELETE SITE',
            'delete_environments' => '1',
            'reason' => 'Duplicate test site.',
        ])
        ->assertRedirect(route('admin.sites'))
        ->assertSessionHas('success');

    expect(Site::withTrashed()->whereKey($site->id)->exists())->toBeFalse();

    $request = DeletionRequest::where('deletable_type', Site::class)
        ->where('deletable_id', $site->id)
        ->first();

    expect($request)->not->toBeNull();
    expect($request->user_id)->toBe($admin->id);
    expect($request->status)->toBe('completed');
});

test('non admins cannot access the system sites screen', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('admin.sites'))
        ->assertForbidden();
});
