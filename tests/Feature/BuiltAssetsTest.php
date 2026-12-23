<?php

use App\Models\User;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->buildDirectory = 'build-test-' . uniqid();
    $manifest = [
        'resources/css/app.css' => [
            'file' => 'assets/app-test.css',
            'src' => 'resources/css/app.css',
            'isEntry' => true,
        ],
        'resources/js/confirm.js' => [
            'file' => 'assets/confirm-test.js',
            'src' => 'resources/js/confirm.js',
            'isEntry' => true,
        ],
        'resources/js/notifications.js' => [
            'file' => 'assets/notifications-test.js',
            'src' => 'resources/js/notifications.js',
            'isEntry' => true,
        ],
        'resources/js/marketing.js' => [
            'file' => 'assets/marketing-test.js',
            'src' => 'resources/js/marketing.js',
            'isEntry' => true,
        ],
    ];

    File::ensureDirectoryExists(public_path($this->buildDirectory));
    File::put(public_path("{$this->buildDirectory}/manifest.json"), json_encode($manifest));

    $this->withVite();
    app(Vite::class)->useBuildDirectory($this->buildDirectory);
});

afterEach(function (): void {
    File::deleteDirectory(public_path($this->buildDirectory));
});

test('every layout loads the built stylesheet instead of the tailwind cdn', function (string $page): void {
    $this->get($page)
        ->assertOk()
        ->assertSee("/{$this->buildDirectory}/assets/app-test.css", false)
        ->assertDontSee('cdn.tailwindcss.com', false);
})->with([
    'marketing home' => '/',
    'marketing shell' => '/privacy',
    'docs shell' => '/docs',
    'guest layout' => '/login',
]);

test('the app layout loads the built stylesheet', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee("/{$this->buildDirectory}/assets/app-test.css", false)
        ->assertDontSee('cdn.tailwindcss.com', false);
});

test('the content security policy no longer allows the tailwind cdn', function (): void {
    expect($this->get('/login')->headers->get('Content-Security-Policy'))
        ->not->toContain('cdn.tailwindcss.com');
});
