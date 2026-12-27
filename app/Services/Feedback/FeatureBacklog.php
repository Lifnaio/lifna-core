<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The features people can vote on: open issues with the backlog label in Lifna's public GitHub repository.
 *
 * @phpstan-type Feature array{number: int, title: string, summary: string, url: string}
 */
class FeatureBacklog
{
    private const string CACHE_KEY = 'lifna:feature-backlog';

    private const string FRESH_KEY = 'lifna:feature-backlog:fresh';

    public function enabled(): bool
    {
        return $this->repository() !== null;
    }

    /** @return array<int, Feature>|null Keyed by issue number. Null when GitHub has never answered. */
    public function features(): ?array
    {
        if (! Cache::has(self::FRESH_KEY)) {
            $this->refresh();
        }
        /** @var array<int, Feature>|null $features */
        $features = Cache::get(self::CACHE_KEY);

        return $features;
    }

    /** @phpstan-impure */
    public function has(int $number): bool
    {
        return isset($this->features()[$number]);
    }

    public function refresh(): void
    {
        $repository = $this->repository();
        if ($repository === null) {
            return;
        }

        // Set first, so a slow or failing GitHub is asked once and not by every visitor. The last good list stays.
        Cache::put(self::FRESH_KEY, true, now()->addMinutes(5));

        try {
            $request = Http::acceptJson()->withUserAgent('Lifna')->connectTimeout(3)->timeout(5);
            $id = config('lifna.github.client_id');
            $secret = config('lifna.github.client_secret');
            // Anonymous calls share 60 an hour with everyone on this address; the OAuth app has its own allowance.
            if (is_string($id) && $id !== '' && is_string($secret) && $secret !== '') {
                $request->withBasicAuth($id, $secret);
            }
            $issues = $request->get("https://api.github.com/repos/{$repository}/issues", [
                'state' => 'open',
                'labels' => config()->string('lifna.feedback.label'),
                'per_page' => 100,
            ])->throw()->json();
        } catch (\Throwable $e) {
            Log::warning('Could not read the feature backlog', ['error' => Str::limit($e->getMessage(), 300)]);

            return;
        }
        if (! is_array($issues)) {
            return;
        }

        $features = [];
        foreach ($issues as $issue) {
            // GitHub lists pull requests as issues too.
            if (! is_array($issue)) {
                continue;
            }
            if (isset($issue['pull_request'])) {
                continue;
            }
            if (! is_int($issue['number'] ?? null)) {
                continue;
            }
            if (! is_string($issue['title'] ?? null)) {
                continue;
            }
            $features[$issue['number']] = [
                'number' => $issue['number'],
                'title' => $issue['title'],
                'summary' => $this->summary($issue['body'] ?? null),
                'url' => $this->issueUrl($issue['number']),
            ];
        }
        Cache::forever(self::CACHE_KEY, $features);
    }

    public function issueUrl(int $number): string
    {
        return 'https://github.com/' . $this->repository() . '/issues/' . $number;
    }

    public function newIssueUrl(): string
    {
        return 'https://github.com/' . $this->repository() . '/issues/new?' . http_build_query(['labels' => config('lifna.feedback.label')]);
    }

    private function repository(): ?string
    {
        $repository = config('lifna.feedback.repository');

        return is_string($repository) && preg_match('#^[\w.-]+/[\w.-]+$#', $repository) === 1 ? $repository : null;
    }

    /** The first paragraph of the issue as plain text. */
    private function summary(mixed $body): string
    {
        if (! is_string($body)) {
            return '';
        }
        $paragraph = collect(preg_split('/\R\s*\R/', trim($body)) ?: [])
            ->map(fn (string $part): string => trim($part))
            ->first(fn (string $part): bool => $part !== '' && preg_match('/^(#|<!--|---)/', $part) !== 1, '');
        $text = html_entity_decode(strip_tags(Str::markdown($paragraph, ['html_input' => 'strip', 'allow_unsafe_links' => false])), ENT_QUOTES | ENT_HTML5);

        return Str::limit(Str::squish($text), 280);
    }
}
