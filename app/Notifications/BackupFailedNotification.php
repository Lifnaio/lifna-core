<?php

namespace App\Notifications;

use App\Models\Backup;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BackupFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public Backup $backup) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $site = $this->backup->site;
        $env = $this->backup->environment;

        return (new MailMessage)
            ->error()
            ->subject("[Lifna] Backup failed — {$site->name} / {$env->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("A {$this->backup->type} backup of **{$site->name} / {$env->name}** failed.")
            ->line('You can retry from the backups page.')
            ->action('View backups', url("/sites/{$site->slug}/environments/{$env->slug}/backups"));
    }
}
