<?php

test('BIMI logo is a square SVG Tiny PS file that mailbox providers accept', function (): void {
    $path = public_path('bimi/lifna.svg');

    expect(file_exists($path))->toBeTrue()
        ->and(filesize($path))->toBeLessThan(32 * 1024);

    $svg = simplexml_load_file($path);

    expect($svg)->not->toBeFalse()
        ->and((string) $svg['version'])->toBe('1.2')
        ->and((string) $svg['baseProfile'])->toBe('tiny-ps')
        ->and((string) $svg['viewBox'])->toBe('0 0 512 512')
        ->and(isset($svg['x']) || isset($svg['y']))->toBeFalse()
        ->and((string) $svg->title)->toBe('Lifna');

    // SVG Tiny PS bans scripts, external references, raster images and elliptical arcs in paths.
    $source = (string) file_get_contents($path);

    expect($source)
        ->not->toContain('<script')
        ->not->toContain('<image')
        ->not->toContain('xlink:href')
        ->not->toMatch('/\sd="[^"]*[Aa]/');
});
