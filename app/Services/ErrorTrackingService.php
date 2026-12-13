<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Site;
use App\Models\User;
use App\Notifications\ErrorIssueNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class ErrorTrackingService
{
    private const string APP_ROOT = '/var/www/html/';

    private const int NOTIFICATIONS_PER_HOUR = 5;

    public function __construct(private readonly LogRedactor $redactor) {}

    public function enabled(): bool
    {
        return config()->boolean('lifna.error_tracking.enabled');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function ingest(Environment $env, array $payload): ?ErrorIssue
    {
        $type = $this->stringOrNull($payload['type'] ?? null, 255) ?? 'Error';
        $message = $this->scrub($this->stringOrNull($payload['message'] ?? null, 4000) ?? '');
        $file = $this->relative($payload['file'] ?? null);
        $line = is_numeric($payload['line'] ?? null) ? (int) $payload['line'] : null;
        $fingerprint = $this->fingerprint($type, $message, $file, $line);
        $request = is_array($payload['request'] ?? null) ? $payload['request'] : [];
        $runtime = is_array($payload['runtime'] ?? null) ? $payload['runtime'] : [];
        $userHash = $this->userHash($payload['user_hash'] ?? null);
        $now = now();

        $withinBudget = (bool) RateLimiter::attempt(
            "error-tracking:environment:{$env->id}",
            max(1, config()->integer('lifna.error_tracking.events_per_hour', 500)),
            fn (): bool => true,
            3600,
        );

        $latestEvent = [
            'frames' => $this->frames($payload['frames'] ?? []),
            'request' => [
                'method' => $this->stringOrNull($request['method'] ?? null, 16),
                'path' => $this->path($request['path'] ?? null),
            ],
            'runtime' => [
                'php' => $this->stringOrNull($runtime['php'] ?? null, 32),
                'drupal' => $this->stringOrNull($runtime['drupal'] ?? null, 32),
            ],
        ];

        $commit = $this->currentCommit($env);

        $record = function () use ($env, $fingerprint, $type, $message, $file, $line, $now, $withinBudget, $latestEvent, $userHash, $commit): array {
            /** @var ErrorIssue|null $issue */
            $issue = $env->errorIssues()->where('fingerprint', $fingerprint)->lockForUpdate()->first();

            if (! $issue instanceof ErrorIssue) {
                // Over budget, a flood of new fingerprints is the likeliest cause, so drop them.
                if (! $withinBudget) {
                    return [null, false, false];
                }

                $issue = $env->errorIssues()->create([
                    'fingerprint' => $fingerprint,
                    'type' => $type,
                    'message' => $message,
                    'file' => $file,
                    'line' => $line,
                    'status' => ErrorIssue::STATUS_OPEN,
                    'occurrences' => 1,
                    'first_seen_commit' => $commit,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'latest_event' => $latestEvent,
                ]);
                $notify = true;
                $regressed = false;
            } else {
                $regressed = $issue->status === ErrorIssue::STATUS_RESOLVED;
                $notify = $regressed;
                $issue->forceFill([
                    'occurrences' => $issue->occurrences + 1,
                    'last_seen_at' => $now,
                    'message' => $message,
                    'latest_event' => $withinBudget ? $latestEvent : $issue->latest_event,
                    'status' => $regressed ? ErrorIssue::STATUS_OPEN : $issue->status,
                    'resolved_at' => $regressed ? null : $issue->resolved_at,
                ])->save();
            }

            if ($withinBudget) {
                ErrorEvent::create([
                    'error_issue_id' => $issue->id,
                    'user_hash' => $userHash,
                    'method' => $latestEvent['request']['method'],
                    'path' => $latestEvent['request']['path'],
                    'commit' => $commit,
                    'created_at' => $now,
                ]);
            }

            return [$issue, $notify, $regressed];
        };

        try {
            /** @var array{0: ?ErrorIssue, 1: bool, 2: bool} $result */
            $result = DB::transaction($record);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created the issue first; this time we find it.
            /** @var array{0: ?ErrorIssue, 1: bool, 2: bool} $result */
            $result = DB::transaction($record);
        }
        [$issue, $shouldNotify, $regressed] = $result;

        if ($issue instanceof ErrorIssue && $shouldNotify) {
            $this->notify($env, $issue, $regressed);
        }

        return $issue;
    }

    public function fingerprint(string $type, string $message, ?string $file, ?int $line): string
    {
        // Ids, counts and quoted values change between occurrences of one bug.
        $normalised = preg_replace(
            ['/"[^"]*"|\'[^\']*\'/', '/\b0x[0-9a-f]+\b/i', '/\d+/'],
            ['"…"', '0x…', 'N'],
            $message,
        );

        return hash('sha256', implode('|', [$type, $file ?? '', $line ?? '', $normalised ?? $message]));
    }

    public function scrub(string $text): string
    {
        $text = mb_substr($text, 0, 4000);
        $text = (string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[REDACTED:email]', $text);
        $text = (string) preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[REDACTED:ip]', $text);

        return $this->redactor->redact($text);
    }

    private function notify(Environment $env, ErrorIssue $issue, bool $regressed): void
    {
        $owner = User::query()->find(Site::query()->whereKey($env->site_id)->value('user_id'));
        if (! $owner instanceof User) {
            return;
        }

        $sent = RateLimiter::attempt(
            "error-tracking-mail:environment:{$env->id}",
            self::NOTIFICATIONS_PER_HOUR,
            fn () => $owner->notify(new ErrorIssueNotification($issue, $regressed)),
            3600,
        );

        if ($sent) {
            $issue->forceFill(['notified_at' => now()])->save();
        }
    }

    private function currentCommit(Environment $env): ?string
    {
        $commit = $env->deployments()
            ->where('status', 'success')
            ->whereNotNull('commit_hash')
            ->latest('finished_at')
            ->latest('id')
            ->value('commit_hash');

        return is_string($commit) ? mb_substr($commit, 0, 64) : null;
    }

    /**
     * @return list<array{file: ?string, line: ?int, function: ?string, context: array<int, string>}>
     */
    private function frames(mixed $frames): array
    {
        if (! is_array($frames)) {
            return [];
        }

        $clean = [];
        foreach (array_slice($frames, 0, 50) as $frame) {
            if (! is_array($frame)) {
                continue;
            }

            $context = [];
            foreach (array_slice(is_array($frame['context'] ?? null) ? $frame['context'] : [], 0, 31, true) as $number => $source) {
                if (is_numeric($number) && is_string($source)) {
                    $context[(int) $number] = $this->redactor->redact(mb_substr($source, 0, 240));
                }
            }

            $clean[] = [
                'file' => $this->relative($frame['file'] ?? null),
                'line' => isset($frame['line']) && is_numeric($frame['line']) ? (int) $frame['line'] : null,
                'function' => $this->stringOrNull($frame['function'] ?? null, 255),
                'context' => $context,
            ];
        }

        return $clean;
    }

    private function relative(mixed $file): ?string
    {
        $file = $this->stringOrNull($file, 1024);
        if ($file === null) {
            return null;
        }

        return str_starts_with($file, self::APP_ROOT) ? substr($file, strlen(self::APP_ROOT)) : $file;
    }

    private function path(mixed $path): ?string
    {
        $path = $this->stringOrNull($path, 1024);
        if ($path === null) {
            return null;
        }

        // The reporter already drops query strings; this covers older or custom senders.
        $path = parse_url($path, PHP_URL_PATH);

        return is_string($path) ? $this->scrub($path) : null;
    }

    private function userHash(mixed $hash): ?string
    {
        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/', $hash) === 1 ? $hash : null;
    }

    private function stringOrNull(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }
}
