<?php

namespace App\Console\Commands;

use App\Models\McpGrant;
use App\Notifications\AiConnectionExpiringNotification;
use Illuminate\Console\Command;

class NotifyExpiringAiConnectionsCommand extends Command
{
    protected $signature = 'lifna:notify-expiring-ai-connections';

    protected $description = 'Email customers 30 and 7 days before an AI connection such as Lifna Pilot expires, and when it has';

    public function handle(): int
    {
        $sent = 0;

        McpGrant::with(['user', 'client'])
            ->whereNull('revoked_at')
            ->whereNull('code_hash')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays(30))
            ->where(fn ($q) => $q->whereNull('expiry_warned_days')->orWhere('expiry_warned_days', '>', 0))
            ->each(function (McpGrant $grant) use (&$sent): void {
                $daysLeft = $grant->hasExpired() ? 0 : max(1, (int) ceil(now()->diffInDays($grant->expires_at)));
                $due = match (true) {
                    $daysLeft === 0 => 0,
                    $daysLeft <= 7 => 7,
                    default => 30,
                };

                if ($grant->expiry_warned_days !== null && $grant->expiry_warned_days <= $due) {
                    return;
                }

                // Mark first so a mail failure can't turn into a daily repeat.
                $grant->forceFill(['expiry_warned_days' => $due])->save();
                $grant->user?->notify(new AiConnectionExpiringNotification($grant, $daysLeft));
                $sent++;
            });

        $this->info("Sent {$sent} AI connection expiry email(s).");

        return self::SUCCESS;
    }
}
