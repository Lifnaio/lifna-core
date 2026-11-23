<?php

namespace App\Notifications;

use App\Models\PlatformBackup;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PlatformBackupFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public PlatformBackup $backup) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject('[Lifna] Control-plane backup failed')
            ->greeting("Hi {$notifiable->name},")
            ->line("Control-plane backup #{$this->backup->id} failed.")
            ->line('Review the backup dashboard and the protected application log.');
    }
}
