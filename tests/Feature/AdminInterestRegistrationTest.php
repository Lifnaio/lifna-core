<?php

use App\Models\InterestRegistration;
use App\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
});

function interestRegistration(array $attributes = []): InterestRegistration
{
    return InterestRegistration::create(array_merge([
        'name' => 'Laura Bennett',
        'email' => 'spammer@example.com',
        'company' => null,
        'account_type' => 'agency',
        'message' => 'test message',
    ], $attributes));
}

test('admin can delete an interest registration', function (): void {
    $registration = interestRegistration();

    $this->actingAs($this->admin)
        ->delete(route('admin.interest.destroy', $registration))
        ->assertRedirect(route('admin.interest'))
        ->assertSessionHas('success');

    expect(InterestRegistration::find($registration->id))->toBeNull();
});

test('admin can mark an interest registration as spam and it leaves the inbox', function (): void {
    $spam = interestRegistration();
    $genuine = interestRegistration(['name' => 'Real Lead', 'email' => 'lead@example.com']);

    $this->actingAs($this->admin)
        ->post(route('admin.interest.spam', $spam))
        ->assertRedirect(route('admin.interest'));

    expect($spam->fresh()->isSpam())->toBeTrue();

    // The "Marked … as spam" flash still names the spammer on this request,
    // so check the listed rows rather than the whole page.
    $this->actingAs($this->admin)
        ->get(route('admin.interest'))
        ->assertOk()
        ->assertViewHas('registrations', fn ($registrations): bool => $registrations->pluck('email')->all() === ['lead@example.com'])
        ->assertViewHas('spamCount', 1);

    $this->actingAs($this->admin)
        ->get(route('admin.interest', ['spam' => 1]))
        ->assertOk()
        ->assertSee('spammer@example.com')
        ->assertDontSee('lead@example.com');
});

test('admin can move a spam registration back to the inbox', function (): void {
    $registration = interestRegistration();
    $registration->forceFill(['spam_at' => now()])->save();

    $this->actingAs($this->admin)
        ->delete(route('admin.interest.not-spam', $registration))
        ->assertRedirect(route('admin.interest', ['spam' => 1]));

    expect($registration->fresh()->isSpam())->toBeFalse();
});

test('non-admins cannot delete or mark interest registrations as spam', function (): void {
    $registration = interestRegistration();
    $customer = User::factory()->create(['account_type' => 'customer']);
    $customer->assignRole('customer');

    $this->actingAs($customer)->delete(route('admin.interest.destroy', $registration))->assertForbidden();
    $this->actingAs($customer)->post(route('admin.interest.spam', $registration))->assertForbidden();

    expect($registration->fresh())->not->toBeNull();
    expect($registration->fresh()->isSpam())->toBeFalse();
});
