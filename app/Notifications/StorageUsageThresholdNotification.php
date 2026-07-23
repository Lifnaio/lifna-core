<?php

namespace App\Notifications;

use App\Models\Site;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StorageUsageThresholdNotification extends Notification
{
    use Queueable;

    public function __construct(
        public Site $site,
        public int $threshold,
        public float $usedMb,
        public int $quotaMb,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $usedGb = $this->usedMb / 1024;
        $quotaGb = $this->quotaMb / 1024;
        $isFull = $this->threshold >= 100;

        $message = (new MailMessage)
            ->subject("[Lifna] Storage {$this->threshold}% used — {$this->site->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("**{$this->site->name}** is using " . number_format($usedGb, 1) . ' GB of ' . number_format($quotaGb, 1) . " GB storage ({$this->threshold}% threshold).")
            ->action('View storage', url("/sites/{$this->site->slug}"));

        if ($isFull) {
            $message->error()->line('Storage is full. Add storage before the next deploy or content update needs more disk space.');
        } else {
            $message->line('You can add storage from the site page before it reaches the limit.');
        }

        return $message;
    }
}
