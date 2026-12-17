<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Server;
use App\Models\ServerUsageSample;
use App\Models\User;
use App\Notifications\PodAlertNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;

/**
 * Emails admins, and a dedicated server's owner, when a Pod goes offline or runs short of disk or
 * memory, and again when it recovers. Each alert is sent once per episode, not on every check.
 */
class PodAlertService
{
    // Memory must stay high this long before anyone is woken up; a deploy or cache rebuild spikes it briefly.
    public const MEMORY_WINDOW_MINUTES = 30;

    public const MEMORY_MIN_SAMPLES = 3;

    /** @return int Notifications sent */
    public function checkAll(): int
    {
        $sent = 0;
        Server::where('provider', '!=', 'local')
            ->whereNotNull('pod_public_key')
            ->whereIn('status', ['active', 'degraded', 'offline'])
            ->each(function (Server $server) use (&$sent): void {
                $sent += $this->check($server);
            });

        return $sent;
    }

    public function check(Server $server): int
    {
        $raised = (array) ($server->alerts ?? []);
        $current = $this->conditions($server);
        $sent = 0;

        foreach ($current as $kind => $detail) {
            if (! array_key_exists($kind, $raised)) {
                $this->send($server, new PodAlertNotification($server, (string) $kind, $detail));
                $raised[$kind] = now()->toIso8601String();
                $sent++;
            }
        }
        foreach (array_keys($raised) as $kind) {
            if (! array_key_exists($kind, $current)) {
                $this->send($server, new PodAlertNotification($server, (string) $kind, null, resolved: true));
                unset($raised[$kind]);
                $sent++;
            }
        }

        if ($sent > 0) {
            $server->update(['alerts' => $raised === [] ? null : $raised]);
        }

        return $sent;
    }

    /** @return array<string, string> What is wrong now, keyed by alert kind. */
    public function conditions(Server $server): array
    {
        if ($server->status === 'offline') {
            $since = $server->last_heartbeat_at?->diffForHumans() ?? 'a while ago';

            // An offline Pod's last numbers are stale, so they mustn't raise or clear anything else.
            return ['offline' => "It last checked in {$since}."] + array_intersect_key((array) ($server->alerts ?? []), ['disk' => true, 'memory' => true]);
        }

        $conditions = [];
        $disk = $server->usagePercent('disk');
        if ($disk !== null && $disk >= config()->integer('lifna.pod.alert_disk_percent')) {
            $conditions['disk'] = "Its disk is {$disk}% full.";
        }

        $memory = array_values($server->usageSamples()
            ->where('recorded_at', '>=', now()->subMinutes(self::MEMORY_WINDOW_MINUTES))
            ->get()
            ->map(fn (ServerUsageSample $sample): int => $sample->memory_percent)
            ->all());
        $threshold = config()->integer('lifna.pod.alert_memory_percent');
        if (count($memory) >= self::MEMORY_MIN_SAMPLES && min($memory) >= $threshold) {
            $conditions['memory'] = 'Memory use has stayed at ' . min($memory) . '% or more for the last ' . self::MEMORY_WINDOW_MINUTES . ' minutes.';
        }

        return $conditions;
    }

    private function send(Server $server, PodAlertNotification $notification): void
    {
        Notification::send($this->recipients($server), $notification);
    }

    /** @return Collection<int, User> */
    private function recipients(Server $server): Collection
    {
        $recipients = User::administrators();
        $owner = $server->user ?? $server->agency?->owner;
        if ($owner instanceof User) {
            $recipients->push($owner);
        }

        return $recipients->unique('id')->values();
    }
}
