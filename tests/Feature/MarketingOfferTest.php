<?php

declare(strict_types=1);

use App\Services\Billing\Money;
use App\Services\Billing\Plan;
use App\Services\Infrastructure\PublicServerSizes;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\MarketingOffer;
use App\Services\MarketingPages;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

const CLOUD_PAGES = [
    'welcome', 'pricing', 'migrate', 'marketing.how-it-works', 'marketing.drupal-cms', 'marketing.cloud', 'marketing.affordable',
    'marketing.agencies', 'marketing.providers', 'marketing.self-hosted', 'marketing.previews', 'marketing.security',
    'marketing.commerce', 'marketing.freelancers',
];

dataset('cloud pages', CLOUD_PAGES);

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
    $heads = collect(CLOUD_PAGES)
        ->map(fn (string $route): array => marketingHead((string) $this->get(route($route))->getContent()));

    expect($heads->pluck('title')->unique())->toHaveCount(14)
        ->and($heads->pluck('description')->unique())->toHaveCount(14);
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
        'tiers' => ['starter' => ['label' => 'Starter', 'servers' => 1, 'price_pence' => 12300]],
    ]);

    $this->get(route($route))->assertOk()
        ->assertDontSee('£', false)
        ->assertDontSee('123')
        ->assertDontSee('"offers"', false);
})->with('cloud pages');

test('the pricing page says when a price is still to be confirmed', function (): void {
    $this->get(route('pricing'))->assertOk()
        ->assertSee(Plan::PRICE_PENDING)
        ->assertSee('We are finalising the prices.')
        ->assertSee('One server')
        ->assertSee('Up to 15 servers');
});

test('confirmed prices appear on the page and in its structured data', function (): void {
    config()->set('lifna.plans', [
        'prices_confirmed' => true,
        'currency' => 'GBP',
        'tiers' => [
            'starter' => ['label' => 'Starter', 'servers' => 1, 'price_pence' => 1250],
            'professional' => ['label' => 'Professional', 'servers' => 5, 'price_pence' => 3000],
        ],
    ]);

    $this->get(route('pricing'))->assertOk()
        ->assertSee('£12.50')
        ->assertSee('£30')
        ->assertDontSee(Plan::PRICE_PENDING)
        ->assertDontSee('We are finalising the prices.')
        ->assertSee('"offers"', false)
        ->assertSee('"price":"12.50"', false);
});

test('the public pages offer servers Lifna creates at Hetzner and no other way', function (string $route): void {
    config()->set('lifna.plans.prices_confirmed', true);
    $text = strip_tags((string) $this->get(route($route))->getContent());

    expect($text)->not->toMatch('/digital ?ocean|\bAWS\b|amazon web|google cloud|connect (a|an|your own) (\w+ )?server|server I already have|the provider, directly/i');
})->with([...CLOUD_PAGES, 'docs.index', 'docs.guides.index', 'docs.setting-up-a-site', 'register', 'interest.create']);

test('an unknown capability is an error rather than a label', function (): void {
    expect(fn (): string => app(MarketingOffer::class)->status('unknown'))->toThrow(InvalidArgumentException::class);
});

test('the licence named for Lifna Core is the one in the repository', function (): void {
    expect((string) file_get_contents(base_path('LICENSE')))->toContain('Apache License')->toContain('Version 2.0');

    $this->get(route('marketing.self-hosted'))->assertOk()
        ->assertSee('open source under Apache 2.0')
        ->assertSee('no tagged releases or one-command installer');
});

test('marketing pages do not promise uptime, on-call support, savings or a data location', function (string $route): void {
    $text = strip_tags((string) $this->get(route($route))->getContent());

    expect($text)->not->toMatch('/99\.\d|24\/7|on[- ]call|around the clock|guaranteed (uptime|savings)|EU[- ]hosted|hosted in the EU|hosted in the UK|unlimited/i');
})->with('cloud pages');

/** Hetzner's sizes as the catalogue caches them, with taxes and extras switched off so a cost reads straight from here. */
function hetznerSizesOnSale(): void
{
    config()->set('lifna.hetzner.api_token', 'test-token');
    $region = config()->string('lifna.hetzner.default_location');
    $size = fn (string $name, int $cores, float $memory, int $disk, string $eur): array => [
        'name' => $name, 'cores' => $cores, 'memory_gb' => $memory, 'disk_gb' => $disk, 'architecture' => 'x86', 'family' => 'Shared vCPU', 'monthly_eur' => [$region => $eur],
    ];
    Cache::put('lifna.hetzner.catalogue.net', [
        'locations' => [['name' => $region, 'city' => 'Exampleville', 'country' => 'DE']],
        'server_types' => [$size('cx23', 2, 4.0, 40, '4.00'), $size('cx33', 4, 8.0, 80, '7.00'), $size('cx43', 8, 16.0, 160, '13.00'), $size('cx53', 16, 32.0, 320, '25.00')],
    ], now()->addHour());
}

test('the calculator suggests a server with its specs and today’s price', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    hetznerSizesOnSale();
    $steps = app(PublicServerSizes::class)->steps();
    $cost = $steps[1]['cost_pence'];

    expect(array_column($steps, 'memory_gb'))->toBe([4.0, 8.0, 16.0, 32.0])->and($cost)->toBeGreaterThan(0);
    $this->get(route('pricing', ['provider' => 'aws']))->assertOk()
        ->assertSee('data-pricing-calculator', false)
        ->assertSee('aria-label="More: Drupal websites"', false)->assertSee('aria-label="Fewer: Servers"', false)
        ->assertDontSee('data-input="provider"', false)->assertDontSee('data-input="billed"', false)->assertDontSee('data-input="cost"', false)
        ->assertSeeInOrder(['One server', 'Server 1', 'Production', Money::short($cost), '4 vCPU · 8 GB memory · 80 GB disk', Money::short(1500 + $cost)])
        ->assertSeeInOrder(['Visits to each, a month', 'Up to 1,000,000', 'Files on each', 'Valkey', 'Meilisearch', 'RabbitMQ', 'Queue worker'])
        ->assertSee('About 200 GB')->assertDontSee('data-billing', false)
        ->assertSee('Lifna creates each server and sets it up for Drupal')
        ->assertDontSee('ervers Lifna manages');

    config()->set('lifna.plans.management_fee', true);
    $this->get(route('pricing'))->assertSee(Money::short(1500 + app(ServerCatalogue::class)->customerPrice($cost)));
});

test('the pricing page still suggests a size when the provider can’t be reached, and asks it once', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.hetzner.api_token', 'test-token');
    Http::fake(['*' => Http::response([], 503)]);

    $this->get(route('pricing'))->assertOk()->assertSee('One server')->assertSee('8 GB')->assertSee('Shown when you order')->assertSee('a month, plus servers');
    $asked = Http::recorded()->count();
    $this->get(route('pricing'))->assertOk();

    expect($asked)->toBeGreaterThan(0)->and(Http::recorded()->count())->toBe($asked);
});

test('Hetzner shows its shared lifna-ui logo as decoration', function (): void {
    $this->get(route('pricing'))->assertOk()
        ->assertSee('data-brand-logo="hetzner"', false)
        // The provider's name is always written beside its mark, so a label would be read out twice.
        ->assertDontSee('role="img" aria-label="Hetzner', false);
});

test('GitLab’s logo stays off the pages until Lifna Cloud connects to GitLab', function (string $route): void {
    // docs/brand-logos.md in lifna-ui allows this mark only for naming a working integration.
    expect(app(MarketingOffer::class)->status('other_git_hosts'))->not->toBe('available');

    $this->get(route($route))->assertOk()->assertDontSee('data-brand-logo="gitlab"', false);
})->with('cloud pages');

test('the plans feed gives other sites the catalogue, with no price until prices are published', function (): void {
    config()->set('lifna.plans.prices_confirmed', false);
    $this->getJson('/plans.json')->assertOk()->assertJsonPath('plans.0.servers', 1)->assertJsonPath('plans.0.price_pence', null)
        ->assertJsonMissing(['stripe_price_id'])->assertCookieMissing(config('session.cookie'));

    config()->set('lifna.plans.prices_confirmed', true);
    $this->getJson('/plans.json')->assertJsonPath('plans.0.price_pence', 1500)->assertJsonPath('plans.0.launch_price_pence', 1000)->assertJsonPath('plans.2.servers', 15);
});

test('the worked examples are the calculator’s own suggestions at the plan prices', function (): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tiers.starter.price_pence', 1100);
    $this->get(route('pricing'))->assertOk()->assertDontSee('1 small site');

    hetznerSizesOnSale();
    $steps = app(PublicServerSizes::class)->steps();
    $this->get(route('pricing', ['provider' => 'hetzner']))->assertOk()
        ->assertSee('Starter, £11')->assertSee(Money::short(1100 + $steps[0]['cost_pence']))
        ->assertSeeInOrder(['20 small sites', '2 × 8 vCPU, 16 GB', 'Professional, £35', Money::short(3500 + 2 * $steps[2]['cost_pence'])]);
    $this->get(route('pricing', ['provider' => ['x']]))->assertOk();
});

test('nobody is offered client logins or per-site hosting', function (string $route): void {
    $text = strip_tags((string) $this->get(route($route))->getContent());

    expect($text)->not->toMatch('/clients? (can )?(sign|log) in|client (access|portal)|invite (them|clients) as|by number of sites|visitor (limit|allowance)/i');
})->with('cloud pages');

test('replaced addresses lead to the page that covers them', function (): void {
    $this->get('/drupal-hosting-for-developers')->assertStatus(301)->assertRedirect(route('marketing.freelancers'));
    $this->get('/drupal-hosting')->assertStatus(301);
    $this->get('/bring-your-own-server')->assertStatus(302)->assertRedirect(route('marketing.providers'));
});

test('every link between marketing pages works', function (string $route): void {
    preg_match_all('#href="(' . preg_quote(url('/'), '#') . '[^"\\#]*)#', (string) $this->get(route($route))->getContent(), $links);
    foreach (array_unique($links[1]) as $link) {
        $path = (string) parse_url(html_entity_decode($link), PHP_URL_PATH);
        if (! preg_match('#^/(build|images|storage|favicon|manifest|apple)#', $path) && ! str_contains($path, '.')) {
            expect($this->get(html_entity_decode($link))->getStatusCode())->toBeIn([200, 301, 302], $link);
        }
    }
})->with('cloud pages');

test('only names are used for companies that have not allowed their logo in marketing', function (string $route): void {
    config()->set('lifna.plans.prices_confirmed', true);

    expect((string) $this->get(route($route))->getContent())->not->toMatch('/data-brand-logo="(digitalocean|aws|google-cloud)"/');
})->with('cloud pages');

test('nothing public says Lifna manages the servers it sets up', function (string $route): void {
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.management_fee', true);
    $text = strip_tags((string) $this->get(route($route))->getContent());

    expect($text)->not->toMatch('/managed servers?\b|servers? Lifna manages|server management|management fee/i');
})->with([...CLOUD_PAGES, 'docs.index', 'docs.guides.index', 'docs.setting-up-a-site', 'register', 'interest.create']);
