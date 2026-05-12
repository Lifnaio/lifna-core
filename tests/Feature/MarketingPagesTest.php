<?php

use App\Models\User;

test('marketing homepage renders Lifna positioning and interest CTA', function () {
    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('Simple Drupal hosting that keeps itself up to date.')
        ->assertSee('Register interest')
        ->assertSee('Live and test environments')
        ->assertSee('£25');
});

test('logged in users visiting marketing homepage are sent to dashboard', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('welcome'))
        ->assertRedirect(route('dashboard'));
});

test('pricing route points to pricing section on homepage', function () {
    $this->get(route('pricing'))
        ->assertRedirect('/#pricing');
});

test('legal marketing pages render', function (string $route, string $expectedText) {
    $this->get(route($route))
        ->assertOk()
        ->assertSee($expectedText);
})->with([
    ['privacy', 'Privacy Policy'],
    ['terms', 'Terms of Service'],
    ['dpa', 'Data Processing Agreement'],
    ['subprocessors', 'Subprocessors'],
]);
