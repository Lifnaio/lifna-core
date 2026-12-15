<?php

namespace App\Services\Support;

use Illuminate\Support\Str;

/** The help articles on the Support page. Each slug has a view at support/help/articles/{slug}. */
class HelpArticles
{
    /** @var array<string, string> */
    private array $plainText = [];

    private const CATEGORIES = [
        'getting-started' => ['title' => 'Getting started', 'icon' => 'lucide:rocket'],
        'build-and-deploy' => ['title' => 'Build and deploy', 'icon' => 'lucide:git-branch'],
        'go-live' => ['title' => 'Go live', 'icon' => 'lucide:globe'],
        'data' => ['title' => 'Backups and data', 'icon' => 'lucide:database'],
        'teams-and-billing' => ['title' => 'Teams and billing', 'icon' => 'lucide:users'],
        'tools' => ['title' => 'Tools', 'icon' => 'lucide:terminal'],
    ];

    private const ARTICLES = [
        'account-and-sign-in' => [
            'title' => 'Your account and signing in',
            'summary' => 'Sign up with email or GitHub, sign in, change your password, and manage your data.',
            'icon' => 'lucide:user-round',
            'category' => 'getting-started',
            'keywords' => 'signup sign up register email business individual login password github gdpr delete account',
        ],
        'create-a-site' => [
            'title' => 'Create a site',
            'summary' => 'Start from Drupal CMS, Commerce Kickstart or Drupal core, or import a repository from GitHub.',
            'icon' => 'lucide:circle-plus',
            'category' => 'getting-started',
            'keywords' => 'new site drupal cms commerce kickstart import github php version installer',
        ],
        'environments' => [
            'title' => 'Environments and branches',
            'summary' => 'Production, test and preview environments, and how they branch from each other.',
            'icon' => 'lucide:git-fork',
            'category' => 'build-and-deploy',
            'keywords' => 'environment branch preview develop staging test clone data sanitize delete',
        ],
        'deployments' => [
            'title' => 'Deploys',
            'summary' => 'Automatic and manual deploys, what runs during a deploy, and reading the logs.',
            'icon' => 'lucide:rocket',
            'category' => 'build-and-deploy',
            'keywords' => 'deploy deployment push manual automatic queue build commands composer drush updb cim logs failed rollback',
        ],
        'environment-variables' => [
            'title' => 'Environment variables',
            'summary' => 'Add secrets and settings for the whole site or one environment, and paste a .env file.',
            'icon' => 'lucide:key-round',
            'category' => 'build-and-deploy',
            'keywords' => 'env vars variables secrets getenv dotenv paste override inherit',
        ],
        'workers' => [
            'title' => 'Workers and scheduled jobs',
            'summary' => 'Run Drupal queues, cron-style jobs and long-running processes beside your site.',
            'icon' => 'lucide:cog',
            'category' => 'build-and-deploy',
            'keywords' => 'worker queue cron scheduled job process background',
        ],
        'domains-and-ssl' => [
            'title' => 'Domains and SSL',
            'summary' => 'Point your domain at Lifna, verify it and get a free certificate.',
            'icon' => 'lucide:globe',
            'category' => 'go-live',
            'keywords' => 'domain dns cname alias ssl https certificate lets encrypt redirect go live',
        ],
        'email-delivery' => [
            'title' => 'Sending email',
            'summary' => 'Send Drupal email through the Lifna relay or your own SMTP provider.',
            'icon' => 'lucide:mail',
            'category' => 'go-live',
            'keywords' => 'email mail smtp relay spf dkim dmarc symfony mailer',
        ],
        'site-services' => [
            'title' => 'PHP, Redis, search and access',
            'summary' => 'Change the PHP version, add Redis or Meilisearch, and limit who can see a site.',
            'icon' => 'lucide:sliders-horizontal',
            'category' => 'go-live',
            'keywords' => 'php version redis meilisearch search engines noindex ip allow list restrict',
        ],
        'backups' => [
            'title' => 'Backups and restores',
            'summary' => 'Daily backups, backing up on demand, downloading and restoring.',
            'icon' => 'lucide:archive-restore',
            'category' => 'data',
            'keywords' => 'backup restore download database files daily',
        ],
        'exports-and-local-development' => [
            'title' => 'Exports and local development',
            'summary' => 'Download a copy of a site, and pull it into DDEV to work locally.',
            'icon' => 'lucide:laptop',
            'category' => 'data',
            'keywords' => 'export download ddev local pull push database files source code',
        ],
        'teams' => [
            'title' => 'Teams and roles',
            'summary' => 'Work on sites together, invite people and choose what each person can do.',
            'icon' => 'lucide:users',
            'category' => 'teams-and-billing',
            'keywords' => 'team invite member role owner admin developer viewer move site',
        ],
        'billing' => [
            'title' => 'Plans and billing',
            'summary' => 'The free trial, the Live plan, your card and invoices, usage limits and add-ons.',
            'icon' => 'lucide:credit-card',
            'category' => 'teams-and-billing',
            'keywords' => 'billing price plan trial live payment card stripe invoice receipt usage spend storage visitors bandwidth add-on',
        ],
        'cli' => [
            'title' => 'The lifna command-line tool',
            'summary' => 'Install the CLI, sign in, and open shells, run Drush and pull data from your terminal.',
            'icon' => 'lucide:square-terminal',
            'category' => 'tools',
            'keywords' => 'cli command line terminal shell ssh drush brew homebrew install login token',
        ],
        'shell-database-and-logs' => [
            'title' => 'Shell, database and logs in the browser',
            'summary' => 'Run commands, query the database and read Drupal logs without leaving Lifna.',
            'icon' => 'lucide:terminal',
            'category' => 'tools',
            'keywords' => 'shell terminal drush database sql query logs watchdog admin login cron caches',
        ],
        'security-updates' => [
            'title' => 'Security updates',
            'summary' => 'How Lifna finds Drupal security releases and prepares updates for you to review.',
            'icon' => 'lucide:shield-check',
            'category' => 'tools',
            'keywords' => 'security update audit composer pilot pull request preview',
        ],
        'ai-assistants' => [
            'title' => 'Connect an AI assistant',
            'summary' => 'Let Claude or another assistant look after your sites, with only the access you choose.',
            'icon' => 'lucide:sparkles',
            'category' => 'tools',
            'keywords' => 'ai assistant mcp claude connector chatgpt',
        ],
    ];

    /** Articles to suggest on the new ticket form, keyed by ticket type. */
    private const SUGGESTED_FOR_TICKET_TYPE = [
        'general' => ['create-a-site', 'environments', 'cli'],
        'extend_free_period' => ['billing'],
        'agency_discount' => ['billing', 'teams'],
        'billing_issue' => ['billing'],
        'deploy_issue' => ['deployments', 'environment-variables', 'shell-database-and-logs'],
        'domain_issue' => ['domains-and-ssl', 'email-delivery'],
    ];

    /** @return array<string, array{title: string, summary: string, icon: string, category: string, keywords: string}> */
    public function all(): array
    {
        return self::ARTICLES;
    }

    /** @return array{title: string, summary: string, icon: string, category: string, keywords: string}|null */
    public function find(string $slug): ?array
    {
        return self::ARTICLES[$slug] ?? null;
    }

    /** @return array<string, array{title: string, icon: string, articles: array<string, array>}> */
    public function byCategory(): array
    {
        $grouped = [];
        foreach (self::CATEGORIES as $key => $category) {
            $grouped[$key] = [...$category, 'articles' => array_filter(self::ARTICLES, fn (array $article) => $article['category'] === $key)];
        }

        return $grouped;
    }

    public function categoryTitle(string $slug): string
    {
        return self::CATEGORIES[$slug]['title'];
    }

    /**
     * Ranks articles by where the words appear: title, then summary and keywords, then the body.
     *
     * @return array<string, array>
     */
    public function search(string $query): array
    {
        $words = array_filter(preg_split('/\s+/', Str::lower(trim($query))) ?: [], fn (string $word) => mb_strlen($word) > 1);
        if ($words === []) {
            return [];
        }

        $scores = [];
        foreach (self::ARTICLES as $slug => $article) {
            $title = Str::lower($article['title']);
            $meta = Str::lower($article['summary'] . ' ' . $article['keywords']);
            $body = Str::lower($this->plainText($slug));
            $score = 0;
            foreach ($words as $word) {
                $hit = match (true) {
                    str_contains($title, $word) => 5,
                    str_contains($meta, $word) => 3,
                    str_contains($body, $word) => 1,
                    default => 0,
                };
                if ($hit === 0) {
                    continue 2;
                }
                $score += $hit;
            }
            $scores[$slug] = $score;
        }

        arsort($scores);

        return array_map(fn (string $slug) => self::ARTICLES[$slug], array_combine(array_keys($scores), array_keys($scores)));
    }

    /** @return array<string, array> */
    public function suggestedForTicketType(string $type): array
    {
        $slugs = self::SUGGESTED_FOR_TICKET_TYPE[$type] ?? self::SUGGESTED_FOR_TICKET_TYPE['general'];

        return array_intersect_key(self::ARTICLES, array_flip($slugs));
    }

    /** @return array<string, list<string>> */
    public function suggestionMap(): array
    {
        return self::SUGGESTED_FOR_TICKET_TYPE;
    }

    /** @return array{previous: ?string, next: ?string} */
    public function neighbours(string $slug): array
    {
        $slugs = array_keys(array_merge(...array_map(fn (array $c) => $c['articles'], array_values($this->byCategory()))));
        $index = array_search($slug, $slugs, true);

        return [
            'previous' => $index > 0 ? $slugs[$index - 1] : null,
            'next' => $slugs[$index + 1] ?? null,
        ];
    }

    private function plainText(string $slug): string
    {
        return $this->plainText[$slug] ??= html_entity_decode(strip_tags(view('support.help.articles.' . $slug)->render()));
    }
}
