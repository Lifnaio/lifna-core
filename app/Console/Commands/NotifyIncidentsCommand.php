<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PushDevice;
use App\Models\User;
use App\Services\Notifications\AttentionService;
use App\Services\Notifications\WebPushSender;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Compares what needs each person with what they have been told. Deployments, backups and health checks know nothing
 * about notifications, so nothing here can slow or break them.
 */
class NotifyIncidentsCommand extends Command
{
    private const int KEEP_EXPIRED_DAYS = 30;

    protected $signature = 'lifna:notify-incidents';

    protected $description = 'Send push notifications for new incidents and tidy up devices that no longer accept them';

    public function handle(AttentionService $attention): int
    {
        PushDevice::query()->where('expired_at', '<', now()->subDays(self::KEEP_EXPIRED_DAYS))->delete();

        if (! WebPushSender::configured()) {
            $this->info('Push notifications are not set up on this installation.');

            return self::SUCCESS;
        }

        $queued = 0;
        User::query()->whereNull('blocked_at')
            ->whereHas('pushDevices', fn (Builder $devices) => $devices->whereNull('paused_at')->whereNull('expired_at'))
            ->chunkById(100, function ($users) use ($attention, &$queued): void {
                foreach ($users as $user) {
                    try {
                        $queued += $attention->notify($user);
                    } catch (Throwable $e) {
                        // One person's trouble must not keep the news from everyone after them.
                        report($e);
                    }
                }
            });

        $this->info("Queued {$queued} push notification(s).");

        return self::SUCCESS;
    }
}
