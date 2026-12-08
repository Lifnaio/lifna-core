<?php

use App\Models\User;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    Route::middleware('web')->post('/__session-timeout-probe', function (): never {
        throw new TokenMismatchException('CSRF token mismatch.');
    });
});

test('signed-in pages load the session guard', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-session-guard', false);
});

test('guest pages do not load the session guard', function (): void {
    $this->get(route('login'))
        ->assertOk()
        ->assertDontSee('data-session-guard', false);
});

test('a form posted after the session expired redirects to the login page', function (): void {
    $this->post('/__session-timeout-probe')
        ->assertRedirect(route('login'));
});

test('an expired session on a json request still returns 419', function (): void {
    $this->postJson('/__session-timeout-probe')
        ->assertStatus(419);
});

test('a csrf mismatch for a signed-in user still shows page expired', function (): void {
    $this->actingAs(User::factory()->create())
        ->post('/__session-timeout-probe')
        ->assertStatus(419);
});
