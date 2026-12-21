<?php

use App\Services\MarketingPages;
use Illuminate\Support\Facades\Blade;

beforeEach(function (): void {
    // A preview copies production's APP_URL shape, so the canonical origin must not come from it.
    config()->set('app.url', 'https://preview.example.test');
    config()->set('lifna.canonical_url', 'https://cloud.lifna.io');
});

test('marketing pages name the canonical origin whichever host serves them', function (): void {
    $this->get('https://preview.example.test/pricing?utm_source=test')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="https://cloud.lifna.io/pricing">', false)
        ->assertSee('<meta property="og:url" content="https://cloud.lifna.io/pricing">', false);
});

test('preview hosts are kept out of search results', function (): void {
    $this->get('https://preview.example.test/')
        ->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);

    $this->get('https://preview.example.test/login')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
});

test('the canonical host can be indexed', function (): void {
    $this->get('https://cloud.lifna.io/')
        ->assertOk()
        ->assertHeaderMissing('X-Robots-Tag')
        ->assertDontSee('<meta name="robots"', false)
        ->assertSee('<link rel="canonical" href="https://cloud.lifna.io/">', false);
});

test('robots.txt points crawlers at the sitemap on the canonical host', function (): void {
    $this->get('https://cloud.lifna.io/robots.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
        ->assertSee('Sitemap: https://cloud.lifna.io/sitemap.xml')
        ->assertDontSee('Disallow: /' . "\n", false);
});

// Preview and staging hosts serve the same pages, which would compete with the real site in search results.
test('robots.txt blocks every other host', function (): void {
    $this->get('https://preview.example.test/robots.txt')
        ->assertOk()
        ->assertSee("Disallow: /\n", false)
        ->assertDontSee('Sitemap:');
});

test('the sitemap lists the marketing pages on the canonical host', function (): void {
    $response = $this->get('https://preview.example.test/sitemap.xml')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

    $body = (string) $response->getContent();
    expect($body)->toStartWith('<?xml version="1.0" encoding="UTF-8"?>');
    preg_match_all('#<loc>([^<]+)</loc>#', $body, $matches);
    $locs = $matches[1];

    expect($locs)->toContain('https://cloud.lifna.io/')
        ->toContain('https://cloud.lifna.io/pricing')
        ->toContain('https://cloud.lifna.io/migrate')
        ->toContain('https://cloud.lifna.io/privacy')
        ->and($locs)->each->toStartWith('https://cloud.lifna.io/')
        ->and($locs)->not->toContain('https://cloud.lifna.io/login');
});

test('the hub footer leaves out pages that do not exist yet', function (): void {
    $groups = app(MarketingPages::class)->groups();
    $urls = collect($groups)->flatten(1)->pluck(1);

    expect($urls)->toContain(route('pricing'))
        ->toContain(route('migrate'))
        ->and($urls->every(fn (string $url): bool => str_starts_with($url, url('/'))))->toBeTrue();
});

test('the homepage title leads with Drupal hosting and the price from config', function (): void {
    config()->set('lifna.base_price_pence', 3000);

    $this->get(route('welcome'))
        ->assertOk()
        ->assertSee('<title>Drupal Hosting from £30/month | Lifna Cloud</title>', false)
        ->assertSee(config('lifna.free_trial_days') . '-day free trial.', false);
});

test('marketing pages bundle their icons and link every page in the cluster', function (string $route): void {
    $this->get(route($route))
        ->assertOk()
        ->assertDontSee('code.iconify.design', false)
        ->assertSee('aria-label="All pages"', false)
        ->assertSee('href="' . route('migrate') . '"', false);
})->with(['welcome', 'pricing', 'migrate']);

test('the pricing page title names Drupal hosting pricing', function (): void {
    $this->get(route('pricing'))
        ->assertOk()
        ->assertSee('<title>Drupal Hosting Pricing: £25 a Site a Month | Lifna Cloud</title>', false);
});

test('breadcrumbs mark the current page and publish BreadcrumbList data', function (): void {
    $html = Blade::render('<x-marketing.breadcrumbs :items="$items" />@stack(\'marketing-schema\')', [
        'items' => [['Cloud', 'https://cloud.lifna.io/'], ['Pricing', 'https://cloud.lifna.io/pricing']],
    ]);

    expect($html)->toContain('aria-current="page" class="text-fg-muted">Pricing</li>')
        ->toContain('href="https://cloud.lifna.io/"')
        ->toContain('"@type":"BreadcrumbList"')
        ->toContain('"position":2');
});

test('the byline names the author and the date the page was checked', function (): void {
    $html = Blade::render('<x-marketing.byline author="Chris" role="founder and Drupal developer" checked="2026-12-20" />');

    expect($html)->toContain('Chris')
        ->toContain('founder and Drupal developer')
        ->toContain('<time datetime="2026-12-20">20 Dec 2026</time>');
});

test('the facts row shows each fact with its note', function (): void {
    $html = Blade::render('<x-marketing.facts :items="$items" />', [
        'items' => [['Price', '£25 / month', 'per site'], ['Previews', 'up to 5'], ['PHP', '8.4 · 8.5'], ['Region', 'EU']],
    ]);

    expect($html)->toContain('£25 / month')
        ->toContain('per site')
        ->toContain('up to 5')
        ->toContain('md:grid-cols-4');
});

test('the comparison table numbers its sources', function (): void {
    $html = Blade::render('<x-marketing.compare-table :cols="$cols" :rows="$rows" :sources="$sources" />', [
        'cols' => ['', 'Lifna Cloud', 'Other host'],
        'rows' => [['Price for one live site', '£25 a month', ['$55 a month', 1]]],
        'sources' => [['Other host pricing', 'https://example.com/pricing', '2026-12-20']],
    ]);

    expect($html)->toContain('$55 a month')
        ->toContain('[1]</sup>')
        ->toContain('href="https://example.com/pricing"')
        ->toContain('checked 20 Dec 2026');
});

test('related links and the closing call to action render', function (): void {
    $related = Blade::render('<x-marketing.related :items="$items" />', [
        'items' => [['Guide', 'Drupal hosting costs', 'What you pay for.', 'https://cloud.lifna.io/guides/cost']],
    ]);
    $closing = Blade::render('<x-marketing.closing title="Start free" text="60-day trial."><x-slot:actions><a href="/register">Go</a></x-slot:actions></x-marketing.closing>');

    expect($related)->toContain('01 · Guide')->toContain('href="https://cloud.lifna.io/guides/cost"')
        ->and($closing)->toContain('Start free')->toContain('href="/register"');
});
