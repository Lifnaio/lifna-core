<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

// lifna-ui v0.2 switches its tokens (and the browser's color-scheme) to dark when the OS is dark and the page sets no
// theme. The signed-in app layout is on tokens and follows the theme; every other full page stays light until its
// views are on tokens too.
test('every full-page layout pins the light theme until Core moves onto the lifna-ui tokens', function (): void {
    $unpinned = collect(File::allFiles(resource_path('views')))
        ->filter(fn (SplFileInfo $file): bool => str_contains($file->getContents(), '<html'))
        ->reject(fn (SplFileInfo $file): bool => str_contains($file->getPathname(), 'vendor/mail'))
        ->reject(fn (SplFileInfo $file): bool => $file->getRelativePathname() === 'components/app-layout.blade.php')
        ->reject(fn (SplFileInfo $file): bool => preg_match('/<html[^>]*data-theme="light"/', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($unpinned)->toBe([]);
});

test('the marketing home renders with the light theme pinned', function (): void {
    $this->withoutVite();
    $this->get('/')->assertOk()->assertSee('<html data-theme="light"', false);
});

test('the signed-in app follows the chosen theme and offers the theme toggle', function (): void {
    $html = (string) $this->actingAs(App\Models\User::factory()->create())->get(route('sites.index'))->assertOk()->getContent();

    expect($html)->not->toContain('<html data-theme="light"')->toContain('data-theme-toggle');
});
