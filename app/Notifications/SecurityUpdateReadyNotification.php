<?php

namespace App\Notifications;

use App\Models\SecurityUpdateRun;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SecurityUpdateReadyNotification extends Notification
{
    use Queueable;

    public function __construct(public SecurityUpdateRun $run) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $site = $this->run->site;
        $count = $this->run->packages()->count();

        return (new MailMessage)
            ->subject("[Lifna] Security update ready for review — {$site->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("A weekly security update for **{$site->name}** has been prepared.")
            ->line("{$count} package(s) updated. Test deploy is healthy.")
            ->line('Please review and approve or reject so it can be merged to live.')
            ->action('Review update', url("/sites/{$site->slug}/security-updates/{$this->run->id}"));
    }
}
