<?php

namespace App\Services;

use App\Services\Demo\DemoMode;
use App\Services\Support\HelpArticles;
use Illuminate\Support\Facades\Route;

/**
 * The public marketing pages: one list feeds the sitemap and the footer that links every page in the cluster,
 * so a new page is found by search engines and by readers as soon as it is added here.
 */
class MarketingPages
{
    public function __construct(private readonly HelpArticles $guides) {}

    /** @var array<string, array<int, array{0: string, 1: string}>> group => [[route name, label], ...] */
    private const array GROUPS = [
        'Drupal hosting' => [
            ['welcome', 'Drupal hosting'],
            ['marketing.drupal-cms', 'Drupal CMS hosting'],
            ['marketing.commerce', 'Drupal Commerce hosting'],
            ['marketing.cloud', 'Drupal cloud hosting'],
            ['marketing.affordable', 'Affordable Drupal hosting'],
            ['marketing.agencies', 'Drupal hosting for agencies'],
            ['marketing.freelancers', 'Drupal hosting for freelancers'],
        ],
        'Your infrastructure' => [
            ['marketing.how-it-works', 'How Lifna works'],
            ['marketing.responsibilities', 'What we do, what you do'],
            ['marketing.providers', 'Drupal on Hetzner'],
            ['marketing.self-hosted', 'Self-hosted Drupal management'],
            ['pricing', 'Pricing'],
        ],
        'Working on sites' => [
            ['migrate', 'Drupal migration'],
            ['marketing.previews', 'Drupal preview environments'],
            ['marketing.security', 'Drupal security updates'],
            ['interest.create', 'Register interest'],
        ],
        'Docs' => [
            ['docs.index', 'Developer docs'],
            ['docs.guides.index', 'Guides'],
            ['docs.setting-up-a-site', 'Setting up a site'],
            ['docs.php', 'PHP versions'],
        ],
    ];

    private const array NAV = [
        ['How it works', 'marketing.how-it-works'],
        ['Servers', 'marketing.providers'],
        ['Security', 'marketing.security'],
        ['Agencies', 'marketing.agencies'],
        ['Migrate', 'migrate'],
        ['Pricing', 'pricing'],
        ['Docs', 'docs.index'],
    ];

    private const array LEGAL = ['privacy', 'terms', 'dpa', 'cookies', 'subprocessors', 'access'];

    /**
     * Footer groups with resolved links; a route that does not exist yet is left out rather than linked.
     *
     * @return array<string, array<int, array{0: string, 1: string}>>
     */
    public function groups(): array
    {
        $groups = [];
        foreach (self::GROUPS as $group => $pages) {
            $links = [];
            foreach ($pages as [$name, $label]) {
                if (Route::has($name)) {
                    $links[] = [$label, route($name)];
                }
            }
            if ($links !== []) {
                $groups[$group] = $links;
            }
        }

        return $groups;
    }

    /**
     * The main navigation, with the current page marked.
     *
     * @return array<int, array{0: string, 1: string, 2: bool}>
     */
    public function nav(string $current): array
    {
        return array_map(fn (array $item): array => [$item[0], route($item[1]), $item[1] === $current], self::NAV);
    }

    /** @return array<int, array{0: string, 1: string}> */
    public function footerLinks(): array
    {
        return [
            ['Privacy', route('privacy')],
            ['Terms', route('terms')],
            ['DPA', route('dpa')],
            ['Subprocessors', route('subprocessors')],
            ['What Lifna can access', route('access')],
            ['Pilot', 'https://pilot.lifna.io'],
        ];
    }

    /**
     * Absolute URLs on the canonical host, whichever host the request came in on.
     *
     * @return array<int, string>
     */
    public function sitemapUrls(): array
    {
        $names = array_merge(...array_map(fn (array $pages): array => array_column($pages, 0), array_values(self::GROUPS)));

        return collect([...$names, ...self::LEGAL])
            ->filter(fn (string $name) => Route::has($name))
            ->map(fn (string $name): string => $this->canonical(route($name, [], false)))
            ->merge(array_map(fn (string $slug): string => $this->canonical(route('docs.guides.show', $slug, false)), array_keys($this->guides->all())))
            ->unique()
            ->values()
            ->all();
    }

    public function canonical(string $path): string
    {
        return rtrim(config()->string('lifna.canonical_url'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Preview and staging hosts serve the same pages; only the canonical host may be crawled, and never a demo install.
     */
    public function isCanonicalHost(string $host): bool
    {
        return ! DemoMode::enabled() && strcasecmp($host, (string) parse_url(config()->string('lifna.canonical_url'), PHP_URL_HOST)) === 0;
    }
}
