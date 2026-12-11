<?php

use App\Models\Agency;
use App\Models\DeletionRequest;
use App\Models\Environment;
use App\Models\InterestRegistration;
use App\Models\Site;
use App\Models\User;
use App\Notifications\QueuedResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'agency', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
});

function adminUser(): User
{
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

test('admin can create a user from the users screen', function (): void {
    $admin = adminUser();

    $response = $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => 'New Customer',
        'email' => 'new@example.com',
        'company_name' => 'New Co',
        'account_type' => 'customer',
    ]);

    $response
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('temporary_password');

    $user = User::where('email', 'new@example.com')->first();

    expect($user)->not->toBeNull();
    expect($user->name)->toBe('New Customer');
    expect($user->company_name)->toBe('New Co');
    expect($user->hasRole('customer'))->toBeTrue();
});

test('admin can create a billing exempt user', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => 'Free Customer',
        'email' => 'free@example.com',
        'company_name' => 'Free Co',
        'account_type' => 'customer',
        'billing_exempt' => '1',
    ])->assertRedirect(route('admin.users'));

    $user = User::where('email', 'free@example.com')->first();

    expect($user->isBillingExempt())->toBeTrue();
});

test('admin can mark an existing user no billing and apply it to their sites', function (): void {
    $admin = adminUser();
    $user = User::factory()->create(['billing_exempt' => false]);
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'billing_status' => 'active',
        'billing_started_at' => now(),
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.users.billing-exemption', $user), ['billing_exempt' => '1'])
        ->assertRedirect(route('admin.users'));

    expect($user->fresh()->isBillingExempt())->toBeTrue();
    expect($site->fresh()->billing_status)->toBe('exempt');
    expect($site->fresh()->billing_started_at)->toBeNull();
});

test('admin can return an exempt user to standard billing', function (): void {
    $admin = adminUser();
    $user = User::factory()->create(['billing_exempt' => true]);
    $site = Site::factory()->create([
        'user_id' => $user->id,
        'billing_status' => 'exempt',
        'custom_domain' => 'www.example.com',
        'status' => 'active',
        'trial_ends_at' => null,
    ]);

    $this->actingAs($admin)
        ->patch(route('admin.users.billing-exemption', $user), ['billing_exempt' => '0'])
        ->assertRedirect(route('admin.users'));

    $site->refresh();

    expect($user->fresh()->isBillingExempt())->toBeFalse();
    expect($site->billing_status)->toBe('free');
    expect($site->status)->toBe('billing_required');
    expect($site->trial_ends_at)->not->toBeNull();
});

test('admin users screen offers the billing switch from the row actions menu', function (): void {
    $admin = adminUser();
    $exempt = User::factory()->create(['email' => 'exempt@example.com', 'billing_exempt' => true]);
    $standard = User::factory()->create(['email' => 'standard@example.com', 'billing_exempt' => false]);

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee('data-user-actions', false)
        ->assertSee('Actions for exempt@example.com', false)
        ->assertSee(route('admin.users.billing-exemption', $exempt), false)
        ->assertSee(route('admin.users.billing-exemption', $standard), false)
        ->assertSee('Switch to standard billing')
        ->assertSee('Switch to no billing')
        ->assertDontSee('role="switch"', false);
});

test('admin users screen hides the add user form behind a button', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee('data-add-user-open', false)
        ->assertSee('<dialog id="add-user-dialog"', false)
        ->assertSee('data-open-on-load="false"', false);
});

test('add user drawer reopens when creation fails validation', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)
        ->from(route('admin.users'))
        ->followingRedirects()
        ->post(route('admin.users.store'), [
            'name' => 'Weak Password',
            'email' => 'weak@example.com',
            'account_type' => 'customer',
            'password' => 'short',
        ])
        ->assertOk()
        ->assertSee('data-open-on-load="true"', false);
});

test('admin users screen sends delete through the confirmation page and hides self actions', function (): void {
    $admin = adminUser();
    $other = User::factory()->create();

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee(route('admin.users.confirm-delete', $other), false)
        ->assertDontSee(route('admin.users.confirm-delete', $admin), false)
        ->assertDontSee(route('admin.users.block', $admin), false)
        ->assertDontSee('<form method="POST" action="' . route('admin.users.destroy', $other) . '"', false);
});

test('admin users screen shows the agency a user owns or belongs to', function (): void {
    $admin = adminUser();
    $owner = User::factory()->create(['account_type' => 'agency']);
    $agency = Agency::factory()->create(['owner_id' => $owner->id, 'name' => 'Owned Studio']);
    $member = User::factory()->create(['account_type' => 'agency']);
    $agency->memberships()->create(['user_id' => $member->id, 'role' => 'admin', 'joined_at' => now()]);

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSeeInOrder(['Owned Studio', 'Admin'])
        ->assertSeeInOrder(['Owned Studio', 'Owner']);
});

test('admin sidebar links to the users page for admins only', function (): void {
    $admin = adminUser();
    $customer = User::factory()->create();
    $customer->assignRole('customer');

    $this->actingAs($admin)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('href="' . route('admin.users') . '"', false);

    $this->actingAs($customer)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('href="' . route('admin.users') . '"', false);
});

test('admin user creation form shows a strength indicator', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee('data-password-strength', false)
        ->assertSee('12+ characters')
        ->assertSee('Upper and lower case')
        ->assertSee('Number')
        ->assertSee('Symbol');
});

test('admin supplied user password must be strong', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)->post(route('admin.users.store'), [
        'name' => 'Weak Password',
        'email' => 'weak@example.com',
        'company_name' => 'Weak Co',
        'account_type' => 'customer',
        'password' => 'weak-password',
    ])
        ->assertSessionHasErrors(['password']);

    expect(User::where('email', 'weak@example.com')->exists())->toBeFalse();
});

test('admin can create an account from an interest registration', function (): void {
    $admin = adminUser();
    $registration = InterestRegistration::create([
        'name' => 'Agency Lead',
        'email' => 'agency-lead@example.com',
        'company' => 'Lead Studio',
        'account_type' => 'agency',
        'message' => 'We host Drupal sites.',
    ]);

    $response = $this->actingAs($admin)
        ->post(route('admin.interest.create-user', $registration));

    $response
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('temporary_password');

    $user = User::where('email', 'agency-lead@example.com')->first();

    expect($user)->not->toBeNull();
    expect($user->account_type)->toBe('agency');
    expect($user->company_name)->toBe('Lead Studio');
    expect($user->hasRole('agency'))->toBeTrue();
});

test('admin can reset a user password', function (): void {
    $admin = adminUser();
    $user = User::factory()->create(['password' => Hash::make('old-password')]);

    $response = $this->actingAs($admin)
        ->post(route('admin.users.reset-password', $user));

    $response
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('temporary_password');

    $temporaryPassword = session('temporary_password');
    $user->refresh();

    expect(Hash::check($temporaryPassword, $user->password))->toBeTrue();
});

test('admin can send a one-time password reset link to a user', function (): void {
    Notification::fake();

    $admin = adminUser();
    $user = User::factory()->create(['email' => 'reset-link@example.com']);

    $this->actingAs($admin)
        ->post(route('admin.users.password-reset-link', $user))
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('success', 'Sent a one-time password reset link to reset-link@example.com.');

    Notification::assertSentTo($user, QueuedResetPasswordNotification::class);
});

test('admin can block and unblock a user', function (): void {
    $admin = adminUser();
    $user = User::factory()->create();

    $this->actingAs($admin)
        ->post(route('admin.users.block', $user))
        ->assertRedirect(route('admin.users'));

    expect($user->refresh()->isBlocked())->toBeTrue();

    $this->actingAs($admin)
        ->post(route('admin.users.unblock', $user))
        ->assertRedirect(route('admin.users'));

    expect($user->refresh()->isBlocked())->toBeFalse();
});

test('blocked users cannot log in or continue using authenticated pages', function (): void {
    $user = User::factory()->create([
        'email' => 'blocked@example.com',
        'password' => Hash::make('password'),
        'blocked_at' => now(),
    ]);

    $this->post(route('login.post'), [
        'email' => 'blocked@example.com',
        'password' => 'password',
    ])->assertSessionHasErrors('email');

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));
});

test('admin cannot block their own account', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)
        ->post(route('admin.users.block', $admin))
        ->assertSessionHasErrors('user');

    expect($admin->refresh()->isBlocked())->toBeFalse();
});

test('admin user deletion requires a confirmation step for associated sites', function (): void {
    $admin = adminUser();
    $user = User::factory()->create(['email' => 'confirm-delete@example.com']);
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Confirm Site', 'slug' => 'confirm-site']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($admin)
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee(route('admin.users.confirm-delete', $user), false)
        ->assertDontSee('method="POST" action="' . route('admin.users.destroy', $user) . '"', false);

    $this->actingAs($admin)
        ->get(route('admin.users.confirm-delete', $user))
        ->assertOk()
        ->assertSee('Delete confirm-delete@example.com')
        ->assertSee('This user owns 1 site.')
        ->assertSee('Confirm Site')
        ->assertSee('I understand this will delete all sites owned by this user');

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $user), [
            'confirm' => 'DELETE USER',
        ])
        ->assertSessionHasErrors('delete_sites');

    expect(User::whereKey($user->id)->exists())->toBeTrue();
    expect(Site::whereKey($site->id)->exists())->toBeTrue();
});

test('admin can delete a user account and associated sites', function (): void {
    $admin = adminUser();
    $user = User::factory()->create(['email' => 'delete-me@example.com']);
    $site = Site::factory()->create(['user_id' => $user->id, 'slug' => 'delete-me']);
    Environment::factory()->create(['site_id' => $site->id, 'slug' => 'main']);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $user), [
            'confirm' => 'DELETE USER',
            'delete_sites' => '1',
            'reason' => 'Customer requested removal through support.',
        ])
        ->assertRedirect(route('admin.users'))
        ->assertSessionHas('success');

    expect(User::withTrashed()->whereKey($user->id)->exists())->toBeFalse();
    expect(Site::withTrashed()->whereKey($site->id)->exists())->toBeFalse();

    $request = DeletionRequest::where('deletable_type', User::class)
        ->where('deletable_id', $user->id)
        ->first();

    expect($request)->not->toBeNull();
    expect($request->user_id)->toBe($admin->id);
    expect($request->status)->toBe('completed');
});

test('admin cannot delete their own account', function (): void {
    $admin = adminUser();

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $admin), [
            'confirm' => 'DELETE USER',
        ])
        ->assertSessionHasErrors('user');

    expect(User::whereKey($admin->id)->exists())->toBeTrue();
});
