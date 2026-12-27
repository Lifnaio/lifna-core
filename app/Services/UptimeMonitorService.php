<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\UptimeIncident;
use App\Models\UptimeMonitorGap;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use App\Services\Uptime\OutboundUrlGuard;
use App\Services\Uptime\PublicTarget;
use App\Services\Uptime\UnsafeTargetException;
use Carbon\CarbonImmutable;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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

    public const string UNKNOWN = 'unknown';

    private const int BATCH_SIZE = 25;

    private const int MAX_REDIRECTS = 5;

    // A site whose last check is older than this has unknown status, not its last known one.
    private const int STALE_AFTER_SECONDS = 300;

    private const string LAST_RUN_KEY = 'lifna.uptime.last_run_at';

    public function __construct(private readonly OutboundUrlGuard $guard) {}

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
        $this->recordMissedRuns();

        $results = [];
        $environments = $this->watchedEnvironments();
        foreach ($environments->chunk(self::BATCH_SIZE) as $batch) {
            $results += $this->probe($batch);
        }

        $failed = count(array_filter($results, fn (?string $error): bool => $error !== null && $error !== self::UNKNOWN));
        // Failures only say something about the sites if Lifna itself can reach the internet. If it
        // can't, nothing is recorded and the time counts as unknown; if it can, every failure is real,
        // however many sites fail together.
        if ($failed > 0 && ! $this->monitorIsOnline()) {
            $this->openGap(UptimeMonitorGap::MONITOR_OFFLINE);
            Log::warning('Uptime checks skipped: Lifna could not reach any of its reference addresses.', ['failed_sites' => $failed]);

            return 0;
        }
        $this->closeGaps();
        if ($failed >= 3 && $failed > count($results) / 2) {
            Log::error('Uptime checks: most live sites are failing together.', ['failed' => $failed, 'checked' => count($results)]);
        }

        $sent = 0;
        foreach ($environments as $env) {
            $result = array_key_exists($env->id, $results) ? $results[$env->id] : 'No response.';
            if ($result === self::UNKNOWN) {
                continue;
            }
            $sent += $this->record($env, $result);
        }
        Cache::forever(self::LAST_RUN_KEY, now()->getTimestamp());

        return $sent;
    }

    /** Reference addresses that should always answer; all of them failing means Lifna's own network is down. */
    public function monitorIsOnline(): bool
    {
        $urls = array_values(array_filter(config()->array('lifna.uptime.reference_urls')));
        if ($urls === []) {
            return true;
        }
        $responses = Http::pool(function (Pool $pool) use ($urls): array {
            $requests = [];
            foreach ($urls as $url) {
                if (is_string($url)) {
                    $requests[] = $pool->timeout(5)->withUserAgent('Lifna uptime check')->get($url);
                }
            }

            return $requests;
        });
        foreach ($responses as $response) {
            if ($response instanceof Response && $response->status() < 500) {
                return true;
            }
        }

        return false;
    }

    private function recordMissedRuns(): void
    {
        $last = Cache::get(self::LAST_RUN_KEY);
        if (is_int($last) && now()->getTimestamp() - $last > 180) {
            UptimeMonitorGap::query()->create([
                'started_at' => CarbonImmutable::createFromTimestamp($last),
                'ended_at' => now(),
                'reason' => UptimeMonitorGap::NOT_RUNNING,
            ]);
        }
    }

    private function openGap(string $reason): void
    {
        if (! UptimeMonitorGap::query()->whereNull('ended_at')->exists()) {
            UptimeMonitorGap::query()->create(['started_at' => now(), 'reason' => $reason]);
        }
    }

    private function closeGaps(): void
    {
        UptimeMonitorGap::query()->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    /** Applies one check result: null when the site answered, otherwise why it didn't. */
    public function record(Environment $env, ?string $error): int
    {
        $env->forceFill(['uptime_checked_at' => now()]);
        $env->uptime_monitored_since ??= now();

        if ($error === null) {
            $env->uptime_failures = 0;
            if ($env->uptime_status === self::UP) {
                $env->save();

                return 0;
            }

            $wasDown = $env->uptime_status === self::DOWN;
            $env->forceFill(['uptime_status' => self::UP, 'uptime_status_changed_at' => now()])->save();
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
        // Visitors can't reach the site either way, so it is downtime; but when its Pod has also stopped
        // checking in, the server is the thing to fix, not the site.
        $server = $this->unreachableServer($env);
        if ($server instanceof Server) {
            $error = "The server {$server->name} has stopped checking in with Lifna as well. " . $error;
        }
        $env->forceFill(['uptime_status' => self::DOWN, 'uptime_status_changed_at' => $startedAt])->save();
        $env->uptimeIncidents()->create([
            'started_at' => $startedAt,
            'reason' => mb_substr($error, 0, 255),
            'cause' => $server instanceof Server ? UptimeIncident::CAUSE_SERVER : UptimeIncident::CAUSE_SITE,
        ]);

        return $this->notify($env, new SiteDownNotification($env, reason: $error));
    }

    /**
     * The Pod hosting $env when it has missed its heartbeats. With the site still answering, that is a
     * problem between Lifna and the server, not downtime.
     */
    public function unreachableServer(Environment $env): ?Server
    {
        if ($env->server_id === null) {
            return null;
        }
        $server = Server::query()->find($env->server_id);

        return $server instanceof Server && in_array($server->status, ['offline', 'degraded'], true) ? $server : null;
    }

    /** up, down, or unknown when Lifna has not checked the site recently enough to say. */
    public function currentStatus(Environment $env): string
    {
        if ($env->uptime_checked_at === null || $env->uptime_checked_at->lt(now()->subSeconds(self::STALE_AFTER_SECONDS))) {
            return self::UNKNOWN;
        }

        return in_array($env->uptime_status, [self::UP, self::DOWN], true) ? $env->uptime_status : self::UNKNOWN;
    }

    /**
     * Availability over the last few hours, worked out from incidents and counted only over the time the site
     * was actually being checked. Time before monitoring began, while Lifna could not check, or since the last
     * check went stale is unknown, not up.
     *
     * @return array{availability: float|null, downtime_seconds: int, incidents: int, monitored_seconds: int, unknown_seconds: int}|null
     */
    public function availability(Environment $env, int $hours): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $to = CarbonImmutable::now()->startOfSecond();
        $from = $to->subHours($hours);
        $range = $hours * 3600;
        if ($env->uptime_monitored_since === null) {
            return ['availability' => null, 'downtime_seconds' => 0, 'incidents' => 0, 'monitored_seconds' => 0, 'unknown_seconds' => $range];
        }

        /** @var list<array{0: CarbonImmutable, 1: CarbonImmutable}> $unknown */
        $unknown = [];
        $since = CarbonImmutable::instance($env->uptime_monitored_since);
        if ($since->gt($from)) {
            $unknown[] = [$from, $since->min($to)];
        }
        $gaps = UptimeMonitorGap::query()
            ->where('started_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->get();
        foreach ($gaps as $gap) {
            $unknown[] = [CarbonImmutable::instance($gap->started_at)->max($from), CarbonImmutable::instance($gap->ended_at ?? $to)->min($to)];
        }
        if ($env->uptime_checked_at !== null && $env->uptime_checked_at->lt($to->subSeconds(self::STALE_AFTER_SECONDS))) {
            $unknown[] = [CarbonImmutable::instance($env->uptime_checked_at)->max($from), $to];
        }
        $unknownSeconds = $this->unionSeconds($unknown);

        $incidents = $env->uptimeIncidents()
            ->where('started_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhere('resolved_at', '>', $from))
            ->get();
        $down = [];
        foreach ($incidents as $incident) {
            $down[] = [CarbonImmutable::instance($incident->started_at)->max($from), CarbonImmutable::instance($incident->resolved_at ?? $to)->min($to)];
        }
        // Downtime that overlaps unknown time is counted once, as unknown.
        $downtime = max(0, $this->unionSeconds([...$down, ...$unknown]) - $unknownSeconds);
        $monitored = max(0, $range - $unknownSeconds);

        return [
            'availability' => $monitored > 0 ? round(max(0, $monitored - $downtime) / $monitored * 100, 3) : null,
            'downtime_seconds' => $downtime,
            'incidents' => $incidents->count(),
            'monitored_seconds' => $monitored,
            'unknown_seconds' => $unknownSeconds,
        ];
    }

    /** @param list<array{0: CarbonImmutable, 1: CarbonImmutable}> $spans */
    private function unionSeconds(array $spans): int
    {
        $spans = array_values(array_filter($spans, fn (array $span): bool => $span[1]->gt($span[0])));
        usort($spans, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $total = 0;
        $end = null;
        foreach ($spans as [$start, $stop]) {
            if ($end === null || $start->gte($end)) {
                $total += (int) $start->diffInSeconds($stop);
                $end = $stop;
            } elseif ($stop->gt($end)) {
                $total += (int) $end->diffInSeconds($stop);
                $end = $stop;
            }
        }

        return $total;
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
     * @return array<int, string|null> Per environment id: null when it answered, UNKNOWN when it can't be checked, otherwise why it failed.
     */
    private function probe(Collection $batch): array
    {
        $results = [];
        $targets = [];
        foreach ($batch as $env) {
            try {
                $targets[$env->id] = $this->guard->check($this->checkUrl($env));
            } catch (UnsafeTargetException $e) {
                // Not the site's fault and not proof it is down: an address Lifna won't request is unknown.
                Log::notice('Uptime check skipped for an address Lifna will not request.', ['environment' => $env->id, 'reason' => $e->getMessage()]);
                $results[$env->id] = self::UNKNOWN;
            }
        }

        $responses = Http::pool(fn (Pool $pool): array => collect($targets)->map(
            fn (PublicTarget $target, int $id) => $this->request($pool->as((string) $id), $target)->get($target->url),
        )->values()->all());

        foreach ($targets as $id => $target) {
            $response = $responses[(string) $id] ?? null;
            $results[$id] = $this->failure($this->followRedirects($response, $target));
        }

        return $results;
    }

    /**
     * Redirects are followed by hand so every hop is checked and pinned like the first one.
     */
    private function followRedirects(mixed $response, PublicTarget $target): mixed
    {
        for ($hop = 0; $hop < self::MAX_REDIRECTS && $response instanceof Response && $response->redirect(); $hop++) {
            $location = $response->header('Location');
            if ($location === '') {
                return $response;
            }
            try {
                $target = $this->guard->check($this->absoluteUrl($location, $target->url));
            } catch (UnsafeTargetException $e) {
                return new UnsafeTargetException('It redirects to an address Lifna will not request: ' . $e->getMessage());
            }
            try {
                $response = $this->request(Http::createPendingRequest(), $target)->get($target->url);
            } catch (Throwable $e) {
                return $e;
            }
        }

        return $response instanceof Response && $response->redirect() ? new UnsafeTargetException('It redirects more than ' . self::MAX_REDIRECTS . ' times.') : $response;
    }

    private function request(PendingRequest $request, PublicTarget $target): PendingRequest
    {
        return $request->timeout(self::TIMEOUT_SECONDS)
            ->withUserAgent('Lifna uptime check')
            ->withOptions([RequestOptions::ALLOW_REDIRECTS => false, 'curl' => $target->curlOptions()]);
    }

    private function absoluteUrl(string $location, string $base): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($parts['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');

        return $origin . $dir . $location;
    }

    /** Server errors and no answer at all count as down; a 404 or 403 still means the site is serving. */
    private function failure(mixed $response): ?string
    {
        if ($response instanceof UnsafeTargetException) {
            return self::UNKNOWN;
        }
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
