<?php

use App\Jobs\RefreshSiteFaviconJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteFavicon;
use App\Models\User;
use App\Services\SiteFaviconService;
use App\Services\Uptime\OutboundUrlGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const FAVICON_PNG = "\x89PNG\r\n\x1a\nacme";

beforeEach(function (): void {
    app()->instance(OutboundUrlGuard::class, new OutboundUrlGuard(
        fn (string $host): array => [$host === 'inside.example' ? '10.0.0.5' : '93.184.216.34'], false, [80, 443, 8080],
    ));
});

function faviconSite(array $attributes = []): Site
{
    $site = Site::factory()->for(User::factory())->create($attributes + [
        'name' => 'Acme Pottery', 'slug' => 'acme', 'status' => 'active', 'custom_domain' => 'acme.example', 'custom_domain_verified' => true,
    ]);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active']);

    return $site;
}

/** @param array<string, mixed> $responses Path to response; anything else is a 404 page. */
function fakeFaviconSite(array $responses): void
{
    Http::fake(fn (Request $request) => $responses[$request->url()] ?? Http::response('<html>Not found</html>', 404));
}

test('the sharpest icon the page names is stored and shown on the site card instead of initials', function (): void {
    $site = faviconSite();
    fakeFaviconSite([
        'https://acme.example/' => Http::response('<head><link rel="icon" href="/old.ico"><link rel="icon" sizes="16x16" href="/16.png"><link rel="apple-touch-icon" sizes="180x180" href="themes/acme/touch.png"></head>'),
        'https://acme.example/themes/acme/touch.png' => Http::response(FAVICON_PNG),
        'https://acme.example/old.ico' => Http::response("\x00\x00\x01\x00old"),
    ]);

    $this->actingAs($site->user)->get(route('sites.index'))->assertOk()->assertDontSee('data-site-favicon', false)->assertSee('AP');

    app(SiteFaviconService::class)->refresh($site);

    $favicon = SiteFavicon::query()->sole();
    expect($favicon->dataUri())->toBe('data:image/png;base64,' . base64_encode(FAVICON_PNG))
        ->and($favicon->page_url)->toBe('https://acme.example/');
    $this->actingAs($site->user)->get(route('sites.index'))
        ->assertOk()
        ->assertSee('data-site-favicon', false)
        ->assertSee($favicon->dataUri(), false);
});

test('icons that are missing, too big or not images are passed over for the next one', function (): void {
    $site = faviconSite();
    fakeFaviconSite([
        'https://acme.example/' => Http::response('<link rel="icon" href="/gone.svg"><link rel="icon" sizes="64x64" href="/page.png"><link rel="icon" sizes="96x96" href="/huge.png"><link rel="mask-icon" href="/mask.svg">'),
        'https://acme.example/page.png' => Http::response('<html>Welcome</html>', 200, ['Content-Type' => 'image/png']),
        'https://acme.example/huge.png' => Http::response(FAVICON_PNG . str_repeat('x', SiteFaviconService::MAX_ICON_BYTES)),
        'https://acme.example/favicon.ico' => Http::response("\x00\x00\x01\x00icon"),
    ]);

    app(SiteFaviconService::class)->refresh($site);

    expect(SiteFavicon::query()->sole()->mime)->toBe('image/x-icon');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'mask.svg'));
});

test('a full-size picture used as an icon is shrunk to card size', function (): void {
    $site = faviconSite();
    $picture = imagecreatetruecolor(400, 200);
    for ($x = 0; $x < 400; $x++) {
        for ($y = 0; $y < 200; $y++) {
            imagesetpixel($picture, $x, $y, random_int(0, 0xFFFFFF));
        }
    }
    ob_start();
    imagepng($picture);
    $png = (string) ob_get_clean();
    expect(strlen($png))->toBeGreaterThan(SiteFaviconService::MAX_ICON_BYTES);
    fakeFaviconSite([
        'https://acme.example/' => Http::response('<link rel="icon" href="/photo.png">'),
        'https://acme.example/photo.png' => Http::response($png),
    ]);

    app(SiteFaviconService::class)->refresh($site);

    $favicon = SiteFavicon::query()->sole();
    $size = getimagesizefromstring((string) base64_decode((string) $favicon->data, true));
    expect($favicon->mime)->toBe('image/png')->and([$size[0], $size[1]])->toBe([112, 56]);
})->skip(! function_exists('imagecreatefromstring'), 'Needs the GD extension.');

test('an SVG icon is recognised with or without an XML header', function (string $svg): void {
    $site = faviconSite();
    fakeFaviconSite([
        'https://acme.example/' => Http::response('<link rel="shortcut icon" href="/icon.svg">'),
        'https://acme.example/icon.svg' => Http::response($svg),
    ]);

    app(SiteFaviconService::class)->refresh($site);

    expect(SiteFavicon::query()->sole()->mime)->toBe('image/svg+xml');
})->with(['<svg xmlns="http://www.w3.org/2000/svg"/>', "<?xml version=\"1.0\"?>\n<!-- Acme -->\n<svg xmlns=\"http://www.w3.org/2000/svg\"/>"]);

test('an icon on a private address is never requested, directly or through a redirect', function (): void {
    $site = faviconSite();
    fakeFaviconSite([
        'https://acme.example/' => Http::response('<link rel="icon" href="http://inside.example/a.png"><link rel="icon" href="/hop.png">'),
        'https://acme.example/hop.png' => Http::response('', 302, ['Location' => 'http://inside.example/b.png']),
    ]);

    app(SiteFaviconService::class)->refresh($site);

    expect(SiteFavicon::query()->sole()->dataUri())->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme.example/hop.png');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'inside.example'));
});

test('a site that stops answering keeps its icon, and one that dropped its icon loses it', function (): void {
    $site = faviconSite();
    $site->favicon()->create(['page_url' => 'https://acme.example/', 'mime' => 'image/png', 'data' => base64_encode(FAVICON_PNG), 'checked_at' => now()->subDays(2)]);
    $status = 503;
    Http::fake(function (Request $request) use (&$status) {
        return $request->url() === 'https://acme.example/' ? Http::response('<html></html>', $status) : Http::response('', 404);
    });

    app(SiteFaviconService::class)->refresh($site);
    expect(SiteFavicon::query()->sole()->dataUri())->not->toBeNull()
        ->and(SiteFavicon::query()->sole()->checked_at->isToday())->toBeTrue();

    $status = 200;
    app(SiteFaviconService::class)->refresh($site);
    expect(SiteFavicon::query()->sole()->dataUri())->toBeNull();
});

test('icons are checked for new sites, daily, after a deployment and when the address changes', function (): void {
    Queue::fake();
    $site = faviconSite();
    faviconSite(['slug' => 'atlas', 'status' => 'provisioning', 'custom_domain' => null]);
    $due = fn (): array => app(SiteFaviconService::class)->due()->pluck('slug')->all();

    $this->artisan('lifna:refresh-favicons')->assertSuccessful();
    Queue::assertPushed(RefreshSiteFaviconJob::class, 1);
    Queue::assertPushed(RefreshSiteFaviconJob::class, fn (RefreshSiteFaviconJob $job): bool => $job->siteId === $site->id);

    $favicon = $site->favicon()->create(['page_url' => 'https://acme.example/', 'checked_at' => now()->subHour()]);
    expect($due())->toBe([]);

    $favicon->update(['checked_at' => now()->subHours(25)]);
    expect($due())->toBe(['acme']);

    $favicon->update(['checked_at' => now()->subHour()]);
    $site->update(['last_deploy_at' => now()->subMinute()]);
    expect($due())->toBe(['acme']);

    $site->update(['last_deploy_at' => null, 'custom_domain' => 'new.acme.example']);
    expect($due())->toBe(['acme']);
});
