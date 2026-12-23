<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

// lifna-ui v0.2 switches its tokens (and the browser's color-scheme) to dark when the OS is dark and the page sets no
// theme. Core's views still use raw slate classes, so every full page stays light until its views are on tokens.
test('every full-page layout pins the light theme until Core moves onto the lifna-ui tokens', function (): void {
    $unpinned = collect(File::allFiles(resource_path('views')))
        ->filter(fn (SplFileInfo $file): bool => str_contains($file->getContents(), '<html'))
        ->reject(fn (SplFileInfo $file): bool => str_contains($file->getPathname(), 'vendor/mail'))
        // The marketing layout is built only from lifna-ui tokens, so it follows the visitor's theme.
        ->reject(fn (SplFileInfo $file): bool => str_ends_with($file->getPathname(), 'components/marketing/layout.blade.php'))
        ->reject(fn (SplFileInfo $file): bool => preg_match('/<html[^>]*data-theme="light"/', $file->getContents()) === 1)
        ->map(fn (SplFileInfo $file): string => $file->getRelativePathname())
        ->values()
        ->all();

    expect($unpinned)->toBe([]);
});

test('the marketing pages follow the visitor\'s theme', function (string $route): void {
    $this->withoutVite();
    $this->get(route($route))->assertOk()->assertDontSee('data-theme="light"', false);
})->with(['welcome', 'pricing', 'migrate']);
