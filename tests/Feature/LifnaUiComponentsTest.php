<?php

use App\Models\User;
use Illuminate\Support\Facades\Blade;

test('shared components render from lifna-ui under their bare names', function (): void {
    expect(Blade::render('<x-button>Save</x-button>'))
        ->toContain('bg-fg text-fg-inverse')
        ->toContain('Save');

    expect(Blade::render('<x-card title="Backups">Body</x-card>'))
        ->toContain('Backups')
        ->toContain('rounded-card');
});

test('shared components also render under the lifna namespace', function (): void {
    expect(Blade::render('<x-lifna::alert title="Careful">Body</x-lifna::alert>'))
        ->toContain('role="alert"')
        ->toContain('lucide:triangle-alert');
});

test('lifna-only components still come from the app', function (): void {
    expect(Blade::render('<x-logo />'))->toContain('data-logo-wordmark');
    expect(file_exists(resource_path('views/components/button.blade.php')))->toBeFalse();
});

test('flash messages float in the toast region instead of the page flow', function (): void {
    $user = User::factory()->create();

    $html = $this->actingAs($user)
        ->withSession(['success' => 'Backup started.'])
        ->get(route('dashboard'))
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/aria-label="Status messages" role="region">\s*<div data-toast data-tone="success".*?Backup started\./s');
});

test('pages without flash messages render no toast region', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertDontSee('aria-label="Status messages"', false);
});
