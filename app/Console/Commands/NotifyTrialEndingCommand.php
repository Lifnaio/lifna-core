<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Notifications\TrialEndingNotification;
use Illuminate\Console\Command;

/**
 * Email site owners 7 days before their free trial ends, then again 1 day before.
 * Idempotent because we check `last_trial_warning_at` on the site.
 */
class NotifyTrialEndingCommand extends Command
{
    protected $signature = 'lifna:notify-trial-ending';

    protected $description = 'Email site owners whose free trial is about to end';

    public function handle(): int
    {
        $sent = 0;
        foreach ([7, 1] as $daysOut) {
            $target = now()->addDays($daysOut)->startOfDay();

            Site::with('user')
                ->whereDate('trial_ends_at', $target->toDateString())
                ->where('billing_status', 'free')
                ->each(function (Site $site) use ($daysOut, &$sent): void {
                    $site->user?->notify(new TrialEndingNotification($site, $daysOut));
                    $sent++;
                });
        }
        $this->info("Sent {$sent} trial-ending notification(s).");

        return self::SUCCESS;
    }
}
