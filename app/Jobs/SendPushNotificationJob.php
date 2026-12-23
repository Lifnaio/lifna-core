<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PushResult;
use App\Exceptions\PushDeliveryFailed;
use App\Models\PushDevice;
use App\Models\User;
use App\Services\Notifications\AttentionService;
use App\Services\Notifications\Incident;
use App\Services\Notifications\IncidentMessage;
use App\Services\Notifications\PushDeviceService;
use App\Services\Notifications\WebPushSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One device, one push. The message is written when it is sent, so a retry carries the newest count, drops what has been
 * fixed meanwhile, and says nothing about a site the person has since lost access to.
 */
class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 30;

    /** @param  list<string>  $incidentKeys */
    public function __construct(public readonly int $deviceId, public readonly array $incidentKeys)
    {
        $this->onQueue('default');
    }

    public function handle(AttentionService $attention, WebPushSender $sender, PushDeviceService $devices): void
    {
        $device = PushDevice::query()->with('user')->find($this->deviceId);
        $user = $device?->user;
        if (! $device instanceof PushDevice || ! $device->isReachable() || ! $user instanceof User || $user->isBlocked()) {
            return;
        }

        $now = $attention->current($user);
        $incidents = array_values(array_filter($now->incidents, fn (Incident $incident): bool => in_array($incident->key, $this->incidentKeys, true)));
        if ($incidents === []) {
            return;
        }

        $result = $sender->send($device, IncidentMessage::for($now, $incidents), IncidentMessage::urgency($incidents));
        $devices->record($device, $result);
        if ($result === PushResult::Retry) {
            throw new PushDeliveryFailed("Push service unavailable for device {$device->id}.");
        }
    }
}
