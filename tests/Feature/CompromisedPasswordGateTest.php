<?php

use App\Models\User;
use App\Services\CompromisedPasswordChecker;
use Illuminate\Support\Facades\Hash;

function fakeCompromisedPasswordChecker(array $compromisedPasswords): void
{
    app()->instance(CompromisedPasswordChecker::class, new class($compromisedPasswords) extends CompromisedPasswordChecker
    {
        public function __construct(private readonly array $compromisedPasswords) {}

        public function isCompromised(string $password): bool
        {
            return in_array($password, $this->compromisedPasswords, true);
        }
    });
}

test('login with a compromised password forces an in-app password change', function (): void {
    fakeCompromisedPasswordChecker(['current-password']);

    $user = User::factory()->withoutTwoFactor()->create([
        'email' => 'jane@example.com',
        'password' => Hash::make('current-password'),
    ]);

    $this->post(route('login.post'), [
        'email' => 'jane@example.com',
        'password' => 'current-password',
    ])
        ->assertRedirect(route('account.password.required'))
        ->assertSessionHas('password_change_required', true);

    $this->assertAuthenticatedAs($user);

    $this->get(route('dashboard'))
        ->assertRedirect(route('account.password.required'));

    $this->get(route('account.password.required'))
        ->assertOk()
        ->assertSee('Change your password')
        ->assertSee('known data breach')
        ->assertSee('data-password-strength', false)
        ->assertDontSee('Current password');
});

test('password change gate rejects another compromised password', function (): void {
    fakeCompromisedPasswordChecker(['Another-leaked-password1!']);

    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->withSession(['password_change_required' => true])
        ->patch(route('account.password.required.update'), [
            'password' => 'Another-leaked-password1!',
            'password_confirmation' => 'Another-leaked-password1!',
        ])
        ->assertSessionHasErrors(['password'])
        ->assertSessionHas('password_change_required', true);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});

test('safe password change clears the compromised password gate', function (): void {
    fakeCompromisedPasswordChecker(['current-password']);

    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->withSession([
            'password_change_required' => true,
            'password_change_required_reason' => 'compromised',
            'password_change_required_at' => now()->toIso8601String(),
            'url.intended' => route('sites.index'),
        ])
        ->patch(route('account.password.required.update'), [
            'password' => 'Replacement-safe-password1!',
            'password_confirmation' => 'Replacement-safe-password1!',
        ])
        ->assertRedirect(route('sites.index'))
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('password_change_required');

    expect(Hash::check('Replacement-safe-password1!', $user->fresh()->password))->toBeTrue();

    $this->get(route('dashboard'))
        ->assertOk();
});

test('account password update rejects compromised replacement passwords', function (): void {
    fakeCompromisedPasswordChecker(['Leaked-replacement-password1!']);

    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->patch(route('account.password.update'), [
            'current_password' => 'current-password',
            'password' => 'Leaked-replacement-password1!',
            'password_confirmation' => 'Leaked-replacement-password1!',
        ])
        ->assertSessionHasErrors(['password']);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});

test('password change gate rejects weak replacement passwords', function (): void {
    fakeCompromisedPasswordChecker([]);

    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $this->actingAs($user)
        ->withSession(['password_change_required' => true])
        ->patch(route('account.password.required.update'), [
            'password' => 'weak-password',
            'password_confirmation' => 'weak-password',
        ])
        ->assertSessionHasErrors(['password'])
        ->assertSessionHas('password_change_required', true);

    expect(Hash::check('current-password', $user->fresh()->password))->toBeTrue();
});

test('compromised password gate blocks authenticated github setup', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['password_change_required' => true])
        ->get(route('github.connect'))
        ->assertRedirect(route('account.password.required'));
});
