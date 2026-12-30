<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Services\GitHubAppService;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lifna's public GitHub repository: its releases, and the labelled issues people vote on. The answers are kept for a
 * while, and the last good ones are shown when GitHub fails.
 *
 * @phpstan-type Feature array{number: int, title: string, summary: string, url: string}
 * @phpstan-type Release array{tag: string, notes: string, url: string, published_at: string, commit: ?string}
 */
class FeedbackRepository
{
    private const int FRESH_SECONDS = 600;

    private const int RETRY_SECONDS = 60;

    public function __construct(private readonly GitHubAppService $app) {}

    public function enabled(): bool
    {
        return $this->name() !== null;
    }

    /** @return list<Feature>|null Newest first. Null when GitHub has never answered. */
    public function features(): ?array
    {
        /** @var list<Feature>|null $features */
        $features = $this->remember('features', $this->fetchFeatures(...));

        return $features;
    }

    /** @phpstan-impure */
    public function hasFeature(int $number): bool
    {
        return in_array($number, array_column($this->features() ?? [], 'number'), true);
    }

    /** @return list<Release>|null Newest first. Null when GitHub has never answered. */
    public function releases(): ?array
    {
        /** @var list<Release>|null $releases */
        $releases = $this->remember('releases', $this->fetchReleases(...));

        return $releases;
    }

    /** @return list<Release>|null The releases as last read, without asking GitHub. */
    public function keptReleases(): ?array
    {
        /** @var list<Release>|null $releases */
        $releases = $this->kept('releases')['value'] ?? null;

        return $releases;
    }

    public function forgetFeatures(): void
    {
        $kept = $this->kept('features');
        if ($kept !== null) {
            Cache::forever($this->key('features'), [...$kept, 'until' => 0]);
        }
    }

    public function issueUrl(int $number): string
    {
        return 'https://github.com/' . $this->name() . '/issues/' . $number;
    }

    public function newIssueUrl(): string
    {
        return 'https://github.com/' . $this->name() . '/issues/new?' . http_build_query(['labels' => $this->label()]);
    }

    private function name(): ?string
    {
        $name = config('lifna.feedback.repository');

        return is_string($name) && preg_match('#^[\w.-]+/[\w.-]+$#', $name) === 1 ? $name : null;
    }

    private function label(): string
    {
        return config()->string('lifna.feedback.label');
    }

    /** @return list<Feature> */
    private function fetchFeatures(): array
    {
        $features = [];
        foreach ($this->get('/issues', ['state' => 'open', 'labels' => $this->label(), 'per_page' => 100]) as $issue) {
            // GitHub lists pull requests as issues too.
            if (isset($issue['pull_request'])) {
                continue;
            }
            $number = $issue['number'] ?? null;
            $title = $issue['title'] ?? null;
            if (is_int($number) && is_string($title)) {
                $features[] = ['number' => $number, 'title' => $title, 'summary' => $this->summary($issue['body'] ?? null), 'url' => $this->issueUrl($number)];
            }
        }

        return $features;
    }

    /** @return list<Release> */
    private function fetchReleases(): array
    {
        $commits = [];
        foreach ($this->get('/tags', ['per_page' => 100]) as $tag) {
            $name = $tag['name'] ?? null;
            $sha = data_get($tag, 'commit.sha');
            if (is_string($name) && is_string($sha)) {
                $commits[$name] = $sha;
            }
        }

        $releases = [];
        foreach ($this->get('/releases', ['per_page' => 30]) as $release) {
            $tag = $release['tag_name'] ?? null;
            $published = $release['published_at'] ?? null;
            // A draft has no publication date.
            if (! is_string($tag)) {
                continue;
            }
            if (! is_string($published)) {
                continue;
            }
            $notes = $release['body'] ?? null;
            $releases[] = [
                'tag' => $tag,
                'notes' => is_string($notes) ? Str::limit($notes, 20000) : '',
                'url' => 'https://github.com/' . $this->name() . '/releases/tag/' . rawurlencode($tag),
                'published_at' => $published,
                'commit' => $commits[$tag] ?? null,
            ];
        }

        return $releases;
    }

    /**
     * Any one of these ways in can be refused for reasons that have nothing to do with a public repository: the App may
     * not be installed on it, the OAuth credentials may be out of date, and anonymous calls share a small hourly
     * allowance with every other app on this address. So the next one is tried before giving up.
     *
     * @param  array<string, string|int>  $query
     * @return list<array<mixed>>
     */
    private function get(string $path, array $query): array
    {
        $refusals = [];
        foreach ($this->clients() as $way => $client) {
            try {
                $request = $client();
                if (! $request instanceof PendingRequest) {
                    continue;
                }
                $rows = $request->acceptJson()->withUserAgent('Lifna')->connectTimeout(3)->timeout(5)
                    ->get('https://api.github.com/repos/' . $this->name() . $path, $query)->throw()->json();
                if (is_array($rows)) {
                    return array_values(array_filter($rows, is_array(...)));
                }
                $refusals[] = "{$way}: not a list";
            } catch (\Throwable $e) {
                $refusals[] = "{$way}: " . Str::limit(Str::squish($e->getMessage()), 200);
            }
        }

        throw new \RuntimeException(implode(' | ', $refusals));
    }

    /** @return array<string, Closure(): ?PendingRequest> */
    private function clients(): array
    {
        return [
            'GitHub App' => function (): ?PendingRequest {
                $installation = $this->app->isConfigured() ? $this->app->installationIdFor((string) $this->name()) : null;

                return $installation === null ? null : Http::withToken($this->app->repositoryToken($installation, (string) $this->name(), readOnly: true));
            },
            'OAuth app' => function (): ?PendingRequest {
                $id = config('lifna.github.client_id');
                $secret = config('lifna.github.client_secret');

                return is_string($id) && $id !== '' && is_string($secret) && $secret !== '' ? Http::withBasicAuth($id, $secret) : null;
            },
            'anonymous' => fn (): PendingRequest => Http::createPendingRequest(),
        ];
    }

    /** The first paragraph of the issue as plain text. */
    private function summary(mixed $body): string
    {
        if (! is_string($body)) {
            return '';
        }
        $html = Str::markdown($body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $text = preg_match('#<p>(.*?)</p>#s', $html, $match) === 1 ? html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5) : '';

        return Str::limit(Str::squish($text), 400);
    }

    /**
     * @param  Closure(): list<array<string, mixed>>  $fetch
     * @return array<mixed>|null
     */
    private function remember(string $what, Closure $fetch): ?array
    {
        if (! $this->enabled()) {
            return null;
        }
        $kept = $this->kept($what);
        if ($kept !== null && $kept['until'] > now()->getTimestamp()) {
            return $kept['value'];
        }

        try {
            $entry = ['value' => $fetch(), 'until' => now()->getTimestamp() + self::FRESH_SECONDS];
        } catch (\Throwable $e) {
            Log::warning('Could not read the feedback repository', ['what' => $what, 'error' => $e->getMessage()]);
            $entry = ['value' => $kept['value'] ?? null, 'until' => now()->getTimestamp() + self::RETRY_SECONDS];
        }
        Cache::forever($this->key($what), $entry);

        return $entry['value'];
    }

    /** @return array{value: array<mixed>|null, until: int}|null */
    private function kept(string $what): ?array
    {
        /** @var array{value: array<mixed>|null, until: int}|null $kept */
        $kept = Cache::get($this->key($what));

        return $kept;
    }

    private function key(string $what): string
    {
        return 'lifna:feedback-repository:' . $what . ':' . sha1(strtolower((string) $this->name()) . '|' . $this->label());
    }
}
