<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Notifications\SiteDownNotification;
use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Keeps one Better Stack monitor per live production environment and turns its up/down changes into owner emails.
 * Better Stack does the checking from several regions, so a blip on Lifna's own network can't page anyone.
 */
class UptimeMonitorService
{
    public const string API_URL = 'https://incidents.betterstack.com/api/v6';

    public const int CHECK_SECONDS = 180;

    // Better Stack waits this long after a failed check before opening an incident, so one slow response isn't an outage.
    public const int CONFIRMATION_SECONDS = 60;

    public const int SSL_WARNING_DAYS = 14;

    public const string UP = 'up';

    public const string DOWN = 'down';

    public function enabled(): bool
    {
        return filled(config('lifna.uptime.betterstack_token'));
    }

    /**
     * Creates, repoints or removes monitors so they match the environments that should be watched.
     *
     * @return array{created: int, updated: int, removed: int}
     */
    public function sync(): array
    {
        $counts = ['created' => 0, 'updated' => 0, 'removed' => 0];
        if (! $this->enabled()) {
            return $counts;
        }

        $watched = $this->watchedEnvironments();
        foreach ($watched as $env) {
            $url = $this->monitorUrl($env);
            try {
                if ($env->uptime_monitor_id === null) {
                    $this->create($env, $url);
                    $counts['created']++;
                } elseif ($env->uptime_monitor_url !== $url) {
                    $this->client()->patch("monitors/{$env->uptime_monitor_id}", ['url' => $url])->throw();
                    $env->forceFill(['uptime_monitor_url' => $url])->save();
                    $counts['updated']++;
                }
            } catch (Throwable $e) {
                Log::warning('Could not sync uptime monitor', ['environment_id' => $env->id, 'error' => $e->getMessage()]);
            }
        }

        Environment::withTrashed()
            ->whereNotNull('uptime_monitor_id')
            ->whereNotIn('id', $watched->pluck('id'))
            ->each(function (Environment $env) use (&$counts): void {
                try {
                    $response = $this->client()->delete("monitors/{$env->uptime_monitor_id}");
                    if ($response->failed() && $response->status() !== 404) {
                        $response->throw();
                    }
                    $this->forget($env);
                    $counts['removed']++;
                } catch (Throwable $e) {
                    Log::warning('Could not remove uptime monitor', ['environment_id' => $env->id, 'error' => $e->getMessage()]);
                }
            });

        return $counts;
    }

    /**
     * Reads every monitor's state and emails owners when a site goes down or comes back.
     *
     * @return int Notifications sent
     */
    public function refresh(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $statuses = $this->statuses();
        $sent = 0;

        Environment::query()
            ->whereNotNull('uptime_monitor_id')
            ->with('site')
            ->each(function (Environment $env) use ($statuses, &$sent): void {
                $status = $statuses[$env->uptime_monitor_id] ?? null;
                if ($status === null) {
                    // Deleted in Better Stack by hand: the next sync creates a fresh one.
                    $this->forget($env);

                    return;
                }

                $sent += $this->record($env, $status);
            });

        return $sent;
    }

    /**
     * Applies one monitor state. Only "up" and "down" count; pending, validating, paused and maintenance leave the
     * last known state alone so a recovery isn't announced until Better Stack is sure.
     */
    public function record(Environment $env, string $status): int
    {
        $env->forceFill(['uptime_checked_at' => now()]);
        $previous = $env->uptime_status;

        if (! in_array($status, [self::UP, self::DOWN], true) || $status === $previous) {
            $env->save();

            return 0;
        }

        $downSince = $env->uptime_status_changed_at;
        $env->forceFill(['uptime_status' => $status, 'uptime_status_changed_at' => now()])->save();

        // The first reading of a new monitor is a baseline, not news.
        if ($previous === null && $status === self::UP) {
            return 0;
        }

        $owner = $env->site instanceof Site ? User::query()->find($env->site->user_id) : null;
        if (! $owner instanceof User) {
            return 0;
        }

        $owner->notify(new SiteDownNotification(
            $env,
            recovered: $status === self::UP,
            downSince: $status === self::UP ? Carbon::make($downSince) : null,
        ));

        return 1;
    }

    /**
     * Availability over the last few days from Better Stack, cached briefly because Radar asks on every page view.
     *
     * @return array{availability: float, downtime_seconds: int, incidents: int}|null
     */
    public function availability(Environment $env, int $days): ?array
    {
        if (! $this->enabled() || $env->uptime_monitor_id === null) {
            return null;
        }

        return Cache::remember("uptime-sla:{$env->uptime_monitor_id}:{$days}", now()->addMinutes(10), function () use ($env, $days): ?array {
            try {
                $attributes = $this->client()
                    ->get("monitors/{$env->uptime_monitor_id}/sla", ['from' => "now-{$days}d"])
                    ->throw()
                    ->json('data.attributes');
            } catch (Throwable $e) {
                Log::info('Could not read uptime availability', ['environment_id' => $env->id, 'error' => $e->getMessage()]);

                return null;
            }

            if (! is_array($attributes) || ! is_numeric($attributes['availability'] ?? null)) {
                return null;
            }

            return [
                'availability' => (float) $attributes['availability'],
                'downtime_seconds' => is_numeric($attributes['total_downtime'] ?? null) ? (int) $attributes['total_downtime'] : 0,
                'incidents' => is_numeric($attributes['number_of_incidents'] ?? null) ? (int) $attributes['number_of_incidents'] : 0,
            ];
        });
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

    public function monitorUrl(Environment $env): string
    {
        return rtrim($env->site instanceof Site ? $env->site->main_url : (string) $env->url, '/') . '/';
    }

    private function create(Environment $env, string $url): void
    {
        $site = $env->site;
        $groupId = config('lifna.uptime.betterstack_monitor_group_id');

        $id = $this->client()->post('monitors', array_filter([
            'monitor_type' => 'status',
            'url' => $url,
            'pronounceable_name' => ($site instanceof Site ? $site->name : 'Site') . ' / ' . $env->name,
            'check_frequency' => self::CHECK_SECONDS,
            'confirmation_period' => self::CONFIRMATION_SECONDS,
            'ssl_expiration' => self::SSL_WARNING_DAYS,
            'monitor_group_id' => is_scalar($groupId) && $groupId !== '' ? (string) $groupId : null,
        ], fn (string|int|null $value): bool => $value !== null))->throw()->json('data.id');
        if (! is_scalar($id)) {
            throw new UnexpectedValueException('Better Stack did not return a monitor id.');
        }

        $env->forceFill([
            'uptime_monitor_id' => (string) $id,
            'uptime_monitor_url' => $url,
            'uptime_status' => null,
            'uptime_status_changed_at' => null,
        ])->save();
    }

    private function forget(Environment $env): void
    {
        $env->forceFill([
            'uptime_monitor_id' => null,
            'uptime_monitor_url' => null,
            'uptime_status' => null,
            'uptime_status_changed_at' => null,
            'uptime_checked_at' => null,
        ])->save();
    }

    /** @return array<string, string> Monitor status keyed by monitor id. */
    private function statuses(): array
    {
        $statuses = [];
        $page = 1;
        do {
            $response = $this->client()->get('monitors', ['page' => $page, 'per_page' => 250])->throw();
            foreach ((array) $response->json('data', []) as $monitor) {
                $id = is_array($monitor) ? ($monitor['id'] ?? null) : null;
                $status = is_array($monitor) && is_array($monitor['attributes'] ?? null) ? ($monitor['attributes']['status'] ?? null) : null;
                if (is_scalar($id) && is_string($status)) {
                    $statuses[(string) $id] = $status;
                }
            }
            $page++;
        } while ($response->json('pagination.next') !== null && $page <= 20);

        return $statuses;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(self::API_URL)
            ->withToken(config()->string('lifna.uptime.betterstack_token', ''))
            ->acceptJson()
            ->timeout(15);
    }
}
