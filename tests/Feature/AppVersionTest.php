<?php

use App\Models\User;

test('the account menu shows the live release version', function (): void {
    config()->set('lifna.app_version', 'v1.4.0');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-app-version', false)
        ->assertSee('Lifna v1.4.0');
});

test('the account menu shows no version when none was deployed', function (): void {
    config()->set('lifna.app_version');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-app-version', false);
});
