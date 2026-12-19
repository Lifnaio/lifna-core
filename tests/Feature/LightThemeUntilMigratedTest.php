<?php

use Illuminate\Support\Facades\File;

// lifna-ui v0.2 switches its tokens (and the browser's color-scheme) to dark when the OS is dark and the page sets no
// theme. Core's views still use raw slate classes, so every full page stays light until its views are on tokens.
test('every full-page layout pins the light theme until Core moves onto the lifna-ui tokens', function (): void {
    $unpinned = collect(File::allFiles(resource_path('views')))
        ->filter(fn ($file) => str_contains($file->getContents(), '<html'))
        ->reject(fn ($file) => str_contains($file->getPathname(), 'vendor/mail'))
        ->reject(fn ($file) => preg_match('/<html[^>]*data-theme="light"/', $file->getContents()))
        ->map(fn ($file) => $file->getRelativePathname())
        ->values()
        ->all();

    expect($unpinned)->toBe([]);
});

test('the marketing home renders with the light theme pinned', function (): void {
    $this->withoutVite();
    $this->get('/')->assertOk()->assertSee('<html data-theme="light"', false);
});
