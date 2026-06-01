<?php

use App\Models\User;

test('proxy https requests keep generated redirects secure', function () {
    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.2',
        'HTTP_HOST' => 'app.lifna.io',
        'HTTP_X_FORWARDED_HOST' => 'app.lifna.io',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_PORT' => '443',
    ])
        ->get('/sites')
        ->assertRedirect('https://app.lifna.io/login');
});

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
        ->assertSee($expectedText)
        ->assertDontSee('Placeholder');
})->with([
    ['privacy', 'Privacy Policy'],
    ['terms', 'Terms of Service'],
    ['dpa', 'Data Processing Agreement'],
    ['cookies', 'Cookie Policy'],
    ['subprocessors', 'Subprocessors'],
]);

test('security contact file is published', function () {
    $this->get(route('security.txt'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Contact: mailto:' . config('lifna.legal.security_email'));
});
