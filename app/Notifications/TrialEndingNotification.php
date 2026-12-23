<?php

namespace App\Notifications;

use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TrialEndingNotification extends Notification
{
    use Queueable;

    public function __construct(public Site $site, public int $daysLeft) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("[Lifna] Free period ends in {$this->daysLeft} days — {$this->site->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("Your free development period for **{$this->site->name}** ends in {$this->daysLeft} day(s).")
            ->line('This site is on the earlier per-site plan. Activate its Live plan (£' . number_format(config()->integer('lifna.base_price_pence') / 100, 0) . ' a month) to keep it running.')
            ->action('See the plan', route('sites.settings', $this->site->slug) . '#plan');
    }
}
