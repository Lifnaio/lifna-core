<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\MarketingOffer;
use App\Services\MarketingPages;
use App\Services\WorkspacePlans;

dataset('cloud pages', [
    'welcome', 'pricing', 'migrate', 'marketing.how-it-works', 'marketing.drupal-cms', 'marketing.cloud', 'marketing.affordable',
    'marketing.agencies', 'marketing.providers', 'marketing.self-hosted', 'marketing.previews', 'marketing.security',
]);

/** @return array{title: string, description: string} */
function marketingHead(string $html): array
{
    preg_match('#<title>(.*?)</title>#s', $html, $title);
    preg_match('#<meta name="description" content="(.*?)"#s', $html, $description);

    return ['title' => html_entity_decode($title[1] ?? '', ENT_QUOTES), 'description' => html_entity_decode($description[1] ?? '', ENT_QUOTES)];
}

test('every page has one heading, a social card and valid structured data', function (string $route): void {
    $html = (string) $this->get(route($route))->assertOk()->getContent();
    $head = marketingHead($html);

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and(mb_strlen($head['title']))->toBeBetween(20, 70)
        ->and(mb_strlen($head['description']))->toBeBetween(70, 160)
        ->and($html)->toContain('property="og:image"')
        ->toContain('summary_large_image')
        ->toContain('images/social/lifna-cloud.png');

    preg_match_all('#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $blocks);
    expect($blocks[1])->not->toBeEmpty();
    foreach ($blocks[1] as $block) {
        expect(json_decode($block, true))->toBeArray();
    }
})->with('cloud pages');

test('no two pages share a title or a description', function (): void {
    $heads = collect(['welcome', 'pricing', 'migrate', 'marketing.how-it-works', 'marketing.drupal-cms', 'marketing.cloud', 'marketing.affordable',
        'marketing.agencies', 'marketing.providers', 'marketing.self-hosted', 'marketing.previews', 'marketing.security'])
        ->map(fn (string $route): array => marketingHead((string) $this->get(route($route))->getContent()));

    expect($heads->pluck('title')->unique())->toHaveCount(12)
        ->and($heads->pluck('description')->unique())->toHaveCount(12);
});

test('every page is in the sitemap and the footer', function (string $route): void {
    config()->set('lifna.canonical_url', 'https://cloud.lifna.io');
    $path = route($route, [], false);

    $this->get('/sitemap.xml')->assertSee('<loc>' . app(MarketingPages::class)->canonical($path) . '</loc>', false);
    $this->get(route('welcome'))->assertSee('href="' . route($route) . '"', false);
})->with('cloud pages');

// The agreed prices are still changing. A number must not reach a public page before they are confirmed.
test('no page shows a price until the prices are confirmed', function (string $route): void {
    config()->set('lifna.plans', [
        'prices_confirmed' => false,
        'tiers' => ['starter' => ['label' => 'Starter', 'production_sites' => 1, 'price_pence' => 12300]],
    ]);

    $this->get(route($route))->assertOk()
        ->assertDontSee('£', false)
        ->assertDontSee('123')
        ->assertDontSee('"offers"', false);
})->with('cloud pages');

test('the pricing page says when a price is still to be confirmed', function (): void {
    $this->get(route('pricing'))->assertOk()
        ->assertSee(WorkspacePlans::PRICE_PENDING)
        ->assertSee('We are finalising the prices.')
        ->assertSee('One production site')
        ->assertSee('Up to 20 production sites');
});

test('confirmed prices appear on the page and in its structured data', function (): void {
    config()->set('lifna.plans', [
        'prices_confirmed' => true,
        'currency' => 'GBP',
        'tiers' => [
            'starter' => ['label' => 'Starter', 'production_sites' => 1, 'price_pence' => 1250],
            'team' => ['label' => 'Team', 'production_sites' => 5, 'price_pence' => 3000],
        ],
    ]);

    $this->get(route('pricing'))->assertOk()
        ->assertSee('£12.50')
        ->assertSee('£30')
        ->assertDontSee(WorkspacePlans::PRICE_PENDING)
        ->assertDontSee('We are finalising the prices.')
        ->assertSee('"offers"', false)
        ->assertSee('"price":"12.50"', false);
});

test('provider options that do not exist yet are labelled', function (): void {
    $offer = app(MarketingOffer::class);

    expect($offer->status('lifna_created_server'))->toBe('available')
        ->and($offer->status('own_server'))->toBe('available')
        ->and($offer->status('own_provider_account'))->toBe('development')
        ->and($offer->status('aws'))->toBe('planned')
        ->and($offer->status('google_cloud'))->toBe('planned')
        ->and(fn (): string => $offer->status('unknown'))->toThrow(InvalidArgumentException::class);

    $this->get(route('marketing.providers'))->assertOk()
        ->assertSeeInOrder(['Your own Hetzner or DigitalOcean account', 'In development', 'Amazon Web Services', 'Planned']);
});

test('the licence named for Lifna Core is the one in the repository', function (): void {
    expect((string) file_get_contents(base_path('LICENSE')))->toContain('Apache License')->toContain('Version 2.0');

    $this->get(route('marketing.self-hosted'))->assertOk()
        ->assertSee('open source under Apache 2.0')
        ->assertSee('no tagged releases or one-command installer');
});

test('marketing pages do not promise uptime, savings or a data location', function (string $route): void {
    $text = strip_tags((string) $this->get(route($route))->getContent());

    expect($text)->not->toMatch('/99\.\d|guaranteed (uptime|savings)|EU[- ]hosted|hosted in the EU|hosted in the UK|unlimited/i');
})->with('cloud pages');

test('connecting your own server is called available only once customers are offered it', function (): void {
    config()->set('lifna.pod.enabled', true);
    $form = (string) $this->actingAs(User::factory()->create())->get(route('servers.create'))->assertOk()->getContent();
    $offered = str_contains($form, 'data-provider-option="manual"');

    expect(app(MarketingOffer::class)->status('own_server') === 'available')->toBe($offered);
});

test('named providers show their shared lifna-ui logo as decoration', function (): void {
    $this->get(route('marketing.providers'))->assertOk()
        ->assertSee('data-brand-logo="hetzner"', false)
        ->assertSee('data-brand-logo="digitalocean"', false)
        ->assertSee('data-brand-logo="google-cloud"', false)
        // The provider's name is always written beside its mark, so a label would be read out twice.
        ->assertDontSee('role="img" aria-label="Hetzner', false);
});

test('GitLab’s logo stays off the pages until Lifna Cloud connects to GitLab', function (string $route): void {
    // docs/brand-logos.md in lifna-ui allows this mark only for naming a working integration.
    expect(app(MarketingOffer::class)->status('other_git_hosts'))->not->toBe('available');

    $this->get(route($route))->assertOk()->assertDontSee('data-brand-logo="gitlab"', false);
})->with('cloud pages');
