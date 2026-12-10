<?php

namespace App\Notifications;

use App\Models\UsageRecord;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class UsageOverLimitNotification extends Notification
{
    use Queueable;

    public function __construct(public UsageRecord $usage, public bool $isWarning = false) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $site = $this->usage->site;
        $level = $this->isWarning ? 'approaching its monthly usage limits' : 'exceeded its monthly usage limits';

        $msg = (new MailMessage)
            ->subject('[Lifna] ' . ($this->isWarning ? 'Usage warning' : 'Usage over limit') . " — {$site->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("**{$site->name}** has {$level}.")
            ->action('View usage', route('sites.usage', $site->slug) . '#plan');

        if (! $this->isWarning) {
            $msg->error()->line('Please contact support to discuss an upgrade.');
        }

        return $msg;
    }
}
