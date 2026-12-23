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
        'type' => 'production',
        'last_deploy_at' => now()->subHour(),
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
        'unique_visitors' => 567,
        'db_size_bytes' => 25 * 1024 * 1024,
        'files_size_bytes' => 75 * 1024 * 1024,
        'bandwidth_bytes' => 1024 * 1024 * 1024,
        'storage_warning' => true,
        'recorded_at' => now()->subMinutes(10),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.sites'))
        ->assertOk()
        ->assertSee('Every site on Lifna, whoever owns it.')
        ->assertSee('Ops Drupal')
        ->assertSee('ops@example.com')
        ->assertSee('1/2 healthy')
        ->assertSee('Container failed health check.')
        ->assertSee('100 MB')
        ->assertSee('567 visitors')
        ->assertSee('1,234 page views')
        ->assertSee('Warning');
});

test('admin sites screen does not count traffic for a site that never went live', function (): void {
    $site = Site::factory()->create(['name' => 'Waiting Drupal']);
    Environment::factory()->for($site)->create(['type' => 'production', 'last_deploy_at' => null, 'drupal_installed_at' => null, 'health_ok' => false, 'health_message' => null]);
    $site->usageRecords()->create(['period' => now()->format('Y-m'), 'visits' => 0, 'recorded_at' => now()]);

    $this->actingAs(adminSiteManager())->get(route('admin.sites'))
        ->assertOk()
        ->assertSee('Not live yet')
        ->assertSee('Not counted')
        ->assertDontSee('0 page views')
        ->assertDontSee('0/1 healthy');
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

test('admin can make a site free', function (): void {
    $admin = adminSiteManager();
    $site = Site::factory()->create([
        'billing_status' => 'active',
        'billing_started_at' => now(),
        'status' => 'billing_required',
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.sites.billing-exemption', $site), ['billing_exempt' => '1'])
        ->assertRedirect(route('admin.sites'))
        ->assertSessionHas('success');

    $site->refresh();

    expect($site->isBillingExempt())->toBeTrue();
    expect($site->billing_status)->toBe('exempt');
    expect($site->billing_started_at)->toBeNull();
    expect($site->status)->toBe('active');
});

test('making one site free leaves the owner\'s other sites billed', function (): void {
    $admin = adminSiteManager();
    $owner = User::factory()->create();
    $free = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    $paid = Site::factory()->for($owner)->create(['billing_status' => 'active']);

    $this->actingAs($admin)
        ->patch(route('admin.sites.billing-exemption', $free), ['billing_exempt' => '1']);

    expect($free->fresh()->billing_status)->toBe('exempt');
    expect($paid->fresh()->billing_status)->toBe('active');
});

test('admin can return a free site to standard billing', function (): void {
    $admin = adminSiteManager();
    $site = Site::factory()->create([
        'billing_status' => 'exempt',
        'custom_domain' => 'www.example.com',
        'status' => 'active',
        'trial_ends_at' => null,
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.sites.billing-exemption', $site), ['billing_exempt' => '0'])
        ->assertRedirect(route('admin.sites'));

    $site->refresh();

    expect($site->billing_status)->toBe('free');
    expect($site->status)->toBe('billing_required');
    expect($site->trial_ends_at)->not->toBeNull();
});

test('admin sites screen offers the free switch per site', function (): void {
    $admin = adminSiteManager();
    $free = Site::factory()->create(['billing_status' => 'exempt']);
    $paid = Site::factory()->create(['billing_status' => 'active']);

    $this->actingAs($admin)
        ->get(route('admin.sites'))
        ->assertOk()
        ->assertSee(route('admin.sites.billing-exemption', $free), false)
        ->assertSee(route('admin.sites.billing-exemption', $paid), false)
        ->assertSee('Make free')
        ->assertSee('Charge normally')
        ->assertSee('No billing');
});

test('non admins cannot make a site free', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active']);

    $this->actingAs($user)
        ->patch(route('admin.sites.billing-exemption', $site), ['billing_exempt' => '1'])
        ->assertForbidden();

    expect($site->fresh()->billing_status)->toBe('active');
});

test('a paused preview does not make a site look unhealthy, and bunny requests are not called page views', function (): void {
    $site = Site::factory()->create(['bunny_cdn_enabled' => true, 'bunny_pull_zone_id' => 5]);
    Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active', 'health_ok' => true, 'last_deploy_at' => now()]);
    Environment::factory()->for($site)->create(['type' => 'update', 'slug' => 'security-10', 'status' => 'paused', 'health_ok' => false, 'health_message' => 'Inactive. Start manually to preview this update.']);
    App\Models\UsageRecord::create(['site_id' => $site->id, 'period' => now()->format('Y-m'), 'visits' => 900, 'unique_visitors' => 40, 'recorded_at' => now()->subMinutes(20)]);

    $this->actingAs(adminSiteManager())->get(route('admin.sites', ['health' => 'healthy']))->assertOk()
        ->assertSee('1/1 healthy')->assertDontSee('Inactive. Start manually')
        ->assertSee('900 CDN requests')->assertSee('Measured 20 minutes ago');
});
