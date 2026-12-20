<?php

use App\Models\User;

test('the account menu shows the live release version linked to its notes', function (): void {
    config()->set('lifna.app_version', 'v1.4.0');
    config()->set('lifna.app_version_url', 'https://github.com/c-archer/Lifna/releases/tag/v1.4.0');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee('data-app-version', false)
        ->assertSee('v1.4.0')
        ->assertSee('https://github.com/c-archer/Lifna/releases/tag/v1.4.0', false);
});

test('the account menu shows no version when none was deployed', function (): void {
    config()->set('lifna.app_version');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('data-app-version', false);
});
