<?php

namespace App\Services\Support;

use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;

/**
 * The guides at /docs/guides, open to everyone, and linked from the Support page. Each slug has a view at support/help/articles/{slug}.
 *
 * @phpstan-type Article array{title: string, summary: string, icon: string, category: string, keywords: string}
 */
class HelpArticles
{
    /** @var array<string, string> */
    private array $plainText = [];

    private const array CATEGORIES = [
        'getting-started' => ['title' => 'Getting started', 'icon' => 'lucide:rocket'],
        'build-and-deploy' => ['title' => 'Build and deploy', 'icon' => 'lucide:git-branch'],
        'servers' => ['title' => 'Servers', 'icon' => 'lucide:server'],
        'go-live' => ['title' => 'Go live', 'icon' => 'lucide:globe'],
        'monitoring' => ['title' => 'Monitor', 'icon' => 'lucide:activity'],
        'data' => ['title' => 'Backups and data', 'icon' => 'lucide:database'],
        'teams-and-billing' => ['title' => 'Teams and billing', 'icon' => 'lucide:users'],
        'tools' => ['title' => 'Tools', 'icon' => 'lucide:terminal'],
    ];

    private const array ARTICLES = [
        'account-and-sign-in' => [
            'title' => 'Your account and signing in',
            'summary' => 'Sign up, set up two-factor authentication, choose notifications and manage your data.',
            'icon' => 'lucide:user-round',
            'category' => 'getting-started',
            'keywords' => 'signup sign up register email business individual login password github gdpr delete account two-factor 2fa authenticator recovery codes phone push notifications',
        ],
        'create-a-site' => [
            'title' => 'Create a site',
            'summary' => 'Start from Drupal CMS, Commerce Kickstart or Drupal core, or import a repository from GitHub.',
            'icon' => 'lucide:circle-plus',
            'category' => 'getting-started',
            'keywords' => 'new site drupal cms commerce kickstart import github php version installer',
        ],
        'connect-a-repository' => [
            'title' => 'Create a repository and link GitHub or GitLab',
            'summary' => 'Keep the site’s code in Git, connect it to Lifna, and deploy when you push.',
            'icon' => 'lucide:git-branch',
            'category' => 'getting-started',
            'keywords' => 'github gitlab bitbucket repository repo git create new link connect import mirror push app token',
        ],
        'migrate-a-site' => [
            'title' => 'Move an existing site to Lifna',
            'summary' => 'Bring the code, database and files across, check them, then switch your domain.',
            'icon' => 'lucide:truck',
            'category' => 'getting-started',
            'keywords' => 'migrate migration move import existing host transfer database files ddev push',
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
        'upgrade-php' => [
            'title' => 'Upgrade PHP',
            'summary' => 'Try a new PHP version on Test, then move Production to it.',
            'icon' => 'lucide:circle-arrow-up',
            'category' => 'build-and-deploy',
            'keywords' => 'php version upgrade update change switch 8.3 8.4 8.5 runtime composer platform drupal 12',
        ],
        'workers' => [
            'title' => 'Workers and scheduled jobs',
            'summary' => 'Run Drupal queues, cron-style jobs and long-running processes beside your site.',
            'icon' => 'lucide:cog',
            'category' => 'build-and-deploy',
            'keywords' => 'worker queue cron scheduled job process background',
        ],
        'site-services' => [
            'title' => 'Services: Valkey, Meilisearch and RabbitMQ',
            'summary' => 'Turn on caching, search and message queues, and connect Drupal to them.',
            'icon' => 'lucide:layers',
            'category' => 'build-and-deploy',
            'keywords' => 'services service add-on addon valkey redis cache meilisearch search rabbitmq queues broker mariadb database memory cpu preset',
        ],
        'servers' => [
            'title' => 'Your servers',
            'summary' => 'Add a server, see how it is doing, move it to a new owner or delete it.',
            'icon' => 'lucide:server',
            'category' => 'servers',
            'keywords' => 'server add order hetzner region size capacity memory cpu disk health transfer owner delete',
        ],
        'resize-a-server' => [
            'title' => 'Resize a server',
            'summary' => 'Pick a bigger size now, plan one for a busy day, or let Lifna do it.',
            'icon' => 'lucide:scaling',
            'category' => 'servers',
            'keywords' => 'resize upgrade scale scaling autoscale bigger memory cpu traffic spike sale busy schedule',
        ],
        'domains-and-ssl' => [
            'title' => 'Domains and SSL',
            'summary' => 'Point your domain at Lifna, verify it and get a free certificate.',
            'icon' => 'lucide:globe',
            'category' => 'go-live',
            'keywords' => 'domain dns cname alias ssl https certificate lets encrypt redirect go live cdn cache',
        ],
        'email-delivery' => [
            'title' => 'Sending email',
            'summary' => 'Send Drupal email through the Lifna relay or your own SMTP provider.',
            'icon' => 'lucide:mail',
            'category' => 'go-live',
            'keywords' => 'email mail smtp relay spf dkim dmarc symfony mailer',
        ],
        'site-access' => [
            'title' => 'Hide or restrict a site',
            'summary' => 'Keep a site out of search engines, or let only certain addresses open it.',
            'icon' => 'lucide:lock',
            'category' => 'go-live',
            'keywords' => 'access search engines google noindex robots ip allow list restrict private password launch',
        ],
        'monitoring' => [
            'title' => 'Errors, performance and uptime',
            'summary' => 'See PHP errors, slow pages and downtime, and get told when a site stops responding.',
            'icon' => 'lucide:activity',
            'category' => 'monitoring',
            'keywords' => 'monitoring errors performance slow uptime downtime down alerts logz log shipping issue',
        ],
        'usage' => [
            'title' => 'Usage and storage',
            'summary' => 'See visitors, bandwidth and storage, and free up space.',
            'icon' => 'lucide:chart-column',
            'category' => 'monitoring',
            'keywords' => 'usage visitors traffic bandwidth storage disk space full',
        ],
        'backups' => [
            'title' => 'Backups and restores',
            'summary' => 'Nightly backups, backing up on demand, downloading and restoring.',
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
            'summary' => 'Servers, workspace plans, the earlier per-site plan, your card and invoices.',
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
            'title' => 'Console, database and logs in the browser',
            'summary' => 'Run commands, query the database and read Drupal logs without leaving Lifna.',
            'icon' => 'lucide:terminal',
            'category' => 'tools',
            'keywords' => 'console shell terminal drush database sql query logs watchdog admin login cron caches',
        ],
        'security-updates' => [
            'title' => 'Security updates',
            'summary' => 'How Lifna finds security problems, prepares the updates, and when it merges them.',
            'icon' => 'lucide:shield-check',
            'category' => 'tools',
            'keywords' => 'security update audit composer npm pilot pull request merge end of life supported versions',
        ],
        'upgrade-drupal' => [
            'title' => 'Upgrade from Drupal 10 to Drupal 11',
            'summary' => 'Drupal 10 no longer gets security fixes. How to check, test and release the upgrade.',
            'icon' => 'lucide:circle-arrow-up',
            'category' => 'build-and-deploy',
            'keywords' => 'upgrade drupal 10 11 major version end of life eol upgrade status rector core unsupported',
        ],
        'ai-assistants' => [
            'title' => 'Connect an AI assistant',
            'summary' => 'Let Claude or another assistant look after your sites, with only the access you choose.',
            'icon' => 'lucide:sparkles',
            'category' => 'tools',
            'keywords' => 'ai assistant mcp claude connector chatgpt',
        ],
        'feature-requests' => [
            'title' => 'What\'s new: releases and feature requests',
            'summary' => 'See which release of Lifna you are on, vote for ideas and ask for new ones.',
            'icon' => 'lucide:lightbulb',
            'category' => 'tools',
            'keywords' => 'feature request idea vote roadmap release version changelog suggestion feedback',
        ],
    ];

    /** Articles to suggest on the new ticket form, keyed by ticket type. */
    private const array SUGGESTED_FOR_TICKET_TYPE = [
        'general' => ['create-a-site', 'connect-a-repository', 'upgrade-php'],
        'extend_free_period' => ['billing'],
        'agency_discount' => ['billing', 'teams'],
        'billing_issue' => ['billing'],
        'deploy_issue' => ['deployments', 'connect-a-repository', 'upgrade-php', 'shell-database-and-logs'],
        'domain_issue' => ['domains-and-ssl', 'email-delivery'],
    ];

    /** @return array<string, Article> */
    public function all(): array
    {
        return self::ARTICLES;
    }

    /** @return Article|null */
    public function find(string $slug): ?array
    {
        return self::ARTICLES[$slug] ?? null;
    }

    /** @return array<string, array{title: string, icon: string, articles: array<string, Article>}> */
    public function byCategory(): array
    {
        $grouped = [];
        foreach (self::CATEGORIES as $key => $category) {
            $grouped[$key] = [...$category, 'articles' => array_filter(self::ARTICLES, fn (array $article): bool => $article['category'] === $key)];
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
     * @return array<string, Article>
     */
    public function search(string $query): array
    {
        $words = array_filter(preg_split('/\s+/', Str::lower(trim($query))) ?: [], fn (string $word): bool => mb_strlen($word) > 1);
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

        return array_map(fn (string $slug): array => self::ARTICLES[$slug], array_combine(array_keys($scores), array_keys($scores)));
    }

    /** @return array<string, list<string>> */
    public function suggestionMap(): array
    {
        return self::SUGGESTED_FOR_TICKET_TYPE;
    }

    /** @return array{previous: ?string, next: ?string} */
    public function neighbours(string $slug): array
    {
        $slugs = array_keys(array_merge(...array_map(fn (array $c): array => $c['articles'], array_values($this->byCategory()))));
        $index = array_search($slug, $slugs, true);

        return [
            'previous' => $index > 0 ? $slugs[$index - 1] : null,
            'next' => $slugs[$index + 1] ?? null,
        ];
    }

    /**
     * The article's HTML with a link target on every section heading, plus the headings for the "On this page" list.
     *
     * @return array{html: string, headings: array<string, string>}
     */
    public function body(string $slug): array
    {
        $html = View::make('support.help.articles.' . $slug)->render();
        $headings = [];
        $html = (string) preg_replace_callback('~<h2(?: id="([^"]+)")?>(.*?)</h2>~s', function (array $match) use (&$headings): string {
            $title = Str::squish(html_entity_decode(strip_tags($match[2]), ENT_QUOTES));
            // The suffix keeps section ids clear of ids the app layout uses, such as "main".
            $id = $match[1] !== '' ? $match[1] : Str::slug($title) . '-section';
            $headings[$id] = $title;

            return '<h2 id="' . e($id) . '">' . $match[2] . '</h2>';
        }, $html);

        return ['html' => $html, 'headings' => $headings];
    }

    /** Gives every command in a docs page its own copy button. */
    public function withCopyButtons(string $html): string
    {
        $blocks = 0;

        return (string) preg_replace_callback('~<pre[^>]*><code>(.*?)</code></pre>~s', function (array $match) use (&$blocks): string {
            return View::make('support.help._command', ['id' => 'command-' . ++$blocks, 'code' => $match[1]])->render();
        }, $html);
    }

    private function plainText(string $slug): string
    {
        return $this->plainText[$slug] ??= html_entity_decode(strip_tags(View::make('support.help.articles.' . $slug)->render()));
    }
}
