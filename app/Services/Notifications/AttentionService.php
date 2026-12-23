<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Jobs\SendPushNotificationJob;
use App\Models\NotificationSetting;
use App\Models\NotifiedIncident;
use App\Models\PushDevice;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Works out a person's count and what to tell them about. The whole calculation runs under a lock on their settings row,
 * so versions come out in the order counts were worked out and two runs can't push the same incident twice.
 */
class AttentionService
{
    /** An incident that comes back within this long is the same episode, so a flapping site isn't announced again. */
    private const int SAME_EPISODE_MINUTES = 30;

    public function __construct(private readonly IncidentFinder $finder) {}

    public function current(User $user): Attention
    {
        return $this->work($user, claim: false, silence: false);
    }

    /** Treats everything outstanding as already known. Used when someone turns notifications on or changes what they want. */
    public function silence(User $user): Attention
    {
        return $this->work($user, claim: false, silence: true);
    }

    /** Queues one push per device for anything new. Returns how many were queued. */
    public function notify(User $user): int
    {
        $attention = $this->work($user, claim: true, silence: false);
        if ($attention->due === []) {
            return 0;
        }

        $keys = array_map(fn (Incident $incident): string => $incident->key, $attention->due);
        $devices = PushDevice::query()->where('user_id', $user->id)->reachable()->get(['id']);
        foreach ($devices as $device) {
            SendPushNotificationJob::dispatch($device->id, $keys);
        }

        return $devices->count();
    }

    private function work(User $user, bool $claim, bool $silence): Attention
    {
        NotificationSetting::forUser($user);

        return DB::transaction(function () use ($user, $claim, $silence): Attention {
            $setting = NotificationSetting::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $incidents = array_values(array_filter($this->finder->for($user), $setting->wants(...)));
            $due = $this->remember($user, $incidents, $claim, $silence);

            $count = $setting->badge_enabled ? count($incidents) : 0;
            if ($count !== $setting->badge_count || $setting->badge_version === 0) {
                // The clock keeps versions rising after a database is restored from an older backup.
                $setting->update(['badge_count' => $count, 'badge_version' => max($setting->badge_version + 1, now()->getTimestampMs())]);
            }

            return new Attention($setting, $incidents, $due);
        });
    }

    /**
     * @param  list<Incident>  $incidents
     * @return list<Incident>
     */
    private function remember(User $user, array $incidents, bool $claim, bool $silence): array
    {
        $known = NotifiedIncident::query()->where('user_id', $user->id)->get()->keyBy('incident_key');
        $due = [];

        foreach ($incidents as $incident) {
            $row = $known->pull($incident->key) ?? new NotifiedIncident(['user_id' => $user->id, 'incident_key' => $incident->key, 'first_seen_at' => now()]);
            if ($row->resolved_at !== null) {
                if ($row->resolved_at->lte(now()->subMinutes(self::SAME_EPISODE_MINUTES))) {
                    $row->fill(['first_seen_at' => now(), 'notified_at' => null]);
                }
                $row->resolved_at = null;
            }
            if ($row->notified_at === null) {
                $settled = $row->first_seen_at->lte(now()->subMinutes($incident->category->settleMinutes()));
                if ($silence || ($claim && $settled)) {
                    $row->notified_at = now();
                }
                if ($claim && $settled) {
                    $due[] = $incident;
                }
            }
            if ($row->isDirty() || ! $row->exists) {
                $row->save();
            }
        }

        foreach ($known as $row) {
            if ($row->resolved_at === null) {
                $row->update(['resolved_at' => now()]);
            } elseif ($row->resolved_at->lte(now()->subMinutes(self::SAME_EPISODE_MINUTES))) {
                $row->delete();
            }
        }

        return $due;
    }
}
