<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\UptimeIncident;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use Carbon\CarbonImmutable;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Checks every live production site from Lifna once a minute, records incidents and emails the owner when a
 * site stops answering and when it comes back. Lifna's own uptime is watched from outside by UptimeRobot.
 */
class UptimeMonitorService
{
    public const string UP = 'up';

    public const string DOWN = 'down';

    // Two failed checks in a row, about two minutes, before anyone is emailed; one slow response isn't an outage.
    public const int FAILURES_BEFORE_DOWN = 2;

    public const int TIMEOUT_SECONDS = 15;

    private const int BATCH_SIZE = 25;

    public function enabled(): bool
    {
        return config()->boolean('lifna.uptime.enabled');
    }

    /** @return int Notifications sent */
    public function checkAll(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $results = [];
        $environments = $this->watchedEnvironments();
        foreach ($environments->chunk(self::BATCH_SIZE) as $batch) {
            $results += $this->probe($batch);
        }

        // When most sites fail at once the problem is almost certainly Lifna's own network, not every customer.
        $failed = count(array_filter($results, fn (?string $error): bool => $error !== null));
        if ($failed >= 3 && $failed > count($results) / 2) {
            return 0;
        }

        $sent = 0;
        foreach ($environments as $env) {
            $sent += $this->record($env, array_key_exists($env->id, $results) ? $results[$env->id] : 'No response.');
        }

        return $sent;
    }

    /** Applies one check result: null when the site answered, otherwise why it didn't. */
    public function record(Environment $env, ?string $error): int
    {
        $env->uptime_checked_at = now();

        if ($error === null) {
            $env->uptime_failures = 0;
            if ($env->uptime_status === self::UP) {
                $env->save();

                return 0;
            }

            $wasDown = $env->uptime_status === self::DOWN;
            $env->uptime_status = self::UP;
            $env->uptime_status_changed_at = now();
            $env->save();
            if (! $wasDown) {
                return 0;
            }

            $incident = $env->uptimeIncidents()->whereNull('resolved_at')->latest('started_at')->first();
            $incident?->update(['resolved_at' => now()]);

            return $this->notify($env, new SiteDownNotification($env, recovered: true, downSince: $incident?->started_at));
        }

        // A deploy shows the "updating" page with a 503 on purpose; that isn't an outage.
        if ($env->actions()->where('type', 'deploy')->where('status', 'running')->exists()) {
            $env->save();

            return 0;
        }

        $env->uptime_failures = min(255, $env->uptime_failures + 1);
        if ($env->uptime_status === self::DOWN || $env->uptime_failures < self::FAILURES_BEFORE_DOWN) {
            $env->save();

            return 0;
        }

        // The site really went down at the first failed check, a minute or so before it was confirmed.
        $startedAt = now()->subMinutes(self::FAILURES_BEFORE_DOWN - 1);
        $env->uptime_status = self::DOWN;
        $env->uptime_status_changed_at = $startedAt;
        $env->save();
        $env->uptimeIncidents()->create(['started_at' => $startedAt, 'reason' => mb_substr($error, 0, 255)]);

        return $this->notify($env, new SiteDownNotification($env, reason: $error));
    }

    /**
     * Availability over the last few hours, worked out from incidents.
     *
     * @return array{availability: float, downtime_seconds: int, incidents: int}|null
     */
    public function availability(Environment $env, int $hours): ?array
    {
        if (! $this->enabled() || $env->uptime_checked_at === null) {
            return null;
        }

        $to = CarbonImmutable::now();
        $from = $to->subHours($hours);
        $incidents = $env->uptimeIncidents()
            ->where('started_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhere('resolved_at', '>', $from))
            ->get();

        $downtime = (int) $incidents->sum(function (UptimeIncident $incident) use ($from, $to): int {
            $start = $incident->started_at->max($from);
            $end = ($incident->resolved_at ?? $to)->min($to);

            return max(0, (int) $start->diffInSeconds($end));
        });
        $range = $hours * 3600;

        return [
            'availability' => round(max(0, $range - $downtime) / $range * 100, 3),
            'downtime_seconds' => $downtime,
            'incidents' => $incidents->count(),
        ];
    }

    /** @return Collection<int, UptimeIncident> */
    public function recentIncidents(Environment $env, int $limit = 5): Collection
    {
        return $env->uptimeIncidents()->latest('started_at')->limit($limit)->get();
    }

    /** @return Collection<int, Environment> */
    public function watchedEnvironments(): Collection
    {
        return Environment::query()
            ->with('site')
            ->where('type', 'production')
            ->where('status', 'active')
            // A site taken offline for unpaid bills is meant to be unreachable, so it mustn't page its owner.
            ->whereHas('site', fn ($query) => $query->where('status', 'active')->whereNotIn('billing_status', ['suspended', 'cancelled']))
            ->get();
    }

    public function checkUrl(Environment $env): string
    {
        return rtrim($env->site instanceof Site ? $env->site->main_url : (string) $env->url, '/') . '/';
    }

    /**
     * @param  Collection<int, Environment>  $batch
     * @return array<int, string|null> Error per environment id, null when it answered.
     */
    private function probe(Collection $batch): array
    {
        $responses = Http::pool(fn (Pool $pool): array => $batch->map(
            fn (Environment $env) => $pool->as((string) $env->id)
                ->timeout(self::TIMEOUT_SECONDS)
                ->withUserAgent('Lifna uptime check')
                ->withOptions([RequestOptions::ALLOW_REDIRECTS => ['max' => 5]])
                ->get($this->checkUrl($env)),
        )->values()->all());

        $results = [];
        foreach ($batch as $env) {
            $results[$env->id] = $this->failure($responses[(string) $env->id] ?? null);
        }

        return $results;
    }

    /** Server errors and no answer at all count as down; a 404 or 403 still means the site is serving. */
    private function failure(mixed $response): ?string
    {
        if ($response instanceof Throwable) {
            return str_contains($response->getMessage(), 'timed out')
                ? 'No response within ' . self::TIMEOUT_SECONDS . ' seconds.'
                : 'Could not connect: ' . mb_substr($response->getMessage(), 0, 200);
        }
        if (! $response instanceof Response) {
            return 'No response.';
        }

        return $response->serverError() ? "It answered with HTTP {$response->status()}." : null;
    }

    private function notify(Environment $env, SiteDownNotification $notification): int
    {
        $owner = $env->site instanceof Site ? User::query()->find($env->site->user_id) : null;
        if (! $owner instanceof User) {
            return 0;
        }
        $owner->notify($notification);

        return 1;
    }
}
