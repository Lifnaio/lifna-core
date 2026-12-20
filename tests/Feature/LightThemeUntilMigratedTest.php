<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

// Pages on the lifna-ui tokens follow the chosen theme. Two stay light: the maintenance page, which is served without
// the built CSS, and the marketing home, whose hero artwork and product preview are drawn for a light page.
test('every full-page layout follows the chosen theme', function (): void {
    $pages = collect(File::allFiles(resource_path('views')))
        ->filter(fn (SplFileInfo $file): bool => str_contains($file->getContents(), '<html'))
        ->reject(fn (SplFileInfo $file): bool => str_contains($file->getPathname(), 'vendor/mail'))
        ->reject(fn (SplFileInfo $file): bool => in_array($file->getRelativePathname(), ['errors/503.blade.php', 'marketing/welcome.blade.php'], true));

    $pinned = $pages->filter(fn (SplFileInfo $file): bool => preg_match('/<html[^>]*data-theme=/', $file->getContents()) === 1);
    $withoutScript = $pages->reject(fn (SplFileInfo $file): bool => str_contains($file->getContents(), '<x-lifna::theme-script />'));

    expect($pinned->map(fn (SplFileInfo $file): string => $file->getRelativePathname())->values()->all())->toBe([])
        ->and($withoutScript->map(fn (SplFileInfo $file): string => $file->getRelativePathname())->values()->all())->toBe([]);
});

test('the marketing home is left as it was while the sign-in page follows the chosen theme', function (): void {
    $this->withoutVite();
    // The public home page belongs to the marketing redesign, so it keeps its own markup and no theme toggle.
    $this->get('/')->assertOk()->assertDontSee('data-theme-toggle', false);
    $this->get(route('login'))->assertOk()->assertDontSee('data-theme="light"', false)->assertSee('lifna-theme', false);
});

test('the signed-in app follows the chosen theme and offers the theme toggle', function (): void {
    $html = (string) $this->actingAs(App\Models\User::factory()->create())->get(route('sites.index'))->assertOk()->getContent();

    expect($html)->not->toContain('<html data-theme="light"')->toContain('data-theme-toggle');
});
