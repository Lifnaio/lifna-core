<?php

namespace App\Notifications;

use App\Models\Deployment;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DeployFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public Deployment $deployment) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $site = $this->deployment->site;
        $envName = $this->deployment->environment->name ?? $this->deployment->branch;

        return (new MailMessage)
            ->error()
            ->subject("[Lifna] Deploy failed — {$site->name} / {$envName}")
            ->greeting("Hi {$notifiable->name},")
            ->line("A deployment to **{$site->name} / {$envName}** failed.")
            ->line('Branch: ' . $this->deployment->branch)
            ->line('Click below to view the deploy log and retry.')
            ->action('View deployment', url("/sites/{$site->slug}/deployments/{$this->deployment->id}"));
    }
}
