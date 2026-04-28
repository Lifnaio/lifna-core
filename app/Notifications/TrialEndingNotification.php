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
            ->line('Add a custom domain to activate billing (£25/month) and keep your site running.')
            ->action('Manage site', url("/sites/{$this->site->slug}"));
    }
}
