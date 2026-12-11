<?php

use Illuminate\Support\Facades\Blade;

test('shared components render from lifna-ui under their bare names', function (): void {
    expect(Blade::render('<x-button>Save</x-button>'))
        ->toContain('bg-purple-700')
        ->toContain('Save');

    expect(Blade::render('<x-card title="Backups">Body</x-card>'))
        ->toContain('Backups')
        ->toContain('rounded-xl');
});

test('shared components also render under the lifna namespace', function (): void {
    expect(Blade::render('<x-lifna::alert title="Careful">Body</x-lifna::alert>'))
        ->toContain('role="alert"')
        ->toContain('bg-amber-50');
});

test('lifna-only components still come from the app', function (): void {
    expect(Blade::render('<x-logo />'))->toContain('data-logo-wordmark');
    expect(file_exists(resource_path('views/components/button.blade.php')))->toBeFalse();
});
