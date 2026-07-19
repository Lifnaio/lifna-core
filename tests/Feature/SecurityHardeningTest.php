<?php

use App\Models\User;
use Illuminate\Support\Facades\Hash;

test('web responses include baseline security headers', function (): void {
    $response = $this->get(route('login'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
        ->assertHeader('Cross-Origin-Opener-Policy', 'same-origin')
        ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
        ->assertHeader('X-Download-Options', 'noopen');

    expect($response->headers->get('Content-Security-Policy'))
        ->toContain("frame-ancestors 'none'")
        ->toContain("object-src 'none'")
        ->toContain("form-action 'self'");
});

test('production https responses include hsts', function (): void {
    config()->set('app.env', 'production');

    $this->withHeader('X-Forwarded-Proto', 'https')
        ->get(route('login'))
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
});

test('production environment example pins secure session cookies', function (): void {
    $env = file_get_contents(base_path('.env.production.example'));

    expect($env)->toContain('SESSION_ENCRYPT=true');
    expect($env)->toContain('SESSION_SECURE_COOKIE=true');
    expect($env)->toContain('SESSION_SAME_SITE=lax');
});

test('login attempts are throttled', function (): void {
    $payload = [
        'email' => 'nobody@example.com',
        'password' => 'wrong-password',
    ];

    for ($i = 0; $i < 5; $i++) {
        $this->from(route('login'))->post(route('login.post'), $payload);
    }

    $this->from(route('login'))
        ->post(route('login.post'), $payload)
        ->assertTooManyRequests();
});

test('password change attempts are throttled', function (): void {
    $user = User::factory()->create([
        'password' => Hash::make('current-password'),
    ]);

    $payload = [
        'current_password' => 'wrong-password',
        'password' => 'New-secure-password1!',
        'password_confirmation' => 'New-secure-password1!',
    ];

    for ($i = 0; $i < 6; $i++) {
        $this->actingAs($user)->patch(route('account.password.update'), $payload);
    }

    $this->actingAs($user)
        ->patch(route('account.password.update'), $payload)
        ->assertTooManyRequests();
});
