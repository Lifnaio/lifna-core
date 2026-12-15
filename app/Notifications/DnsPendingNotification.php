<?php

namespace App\Notifications;

use App\Models\Site;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DnsPendingNotification extends Notification
{
    use Queueable;

    public function __construct(public Site $site) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $target = $this->site->hasBunnyCdn() && $this->site->bunnyDnsTarget()
            ? $this->site->bunnyDnsTarget()
            : $this->site->slug . '.' . $this->site->siteDomain();

        return (new MailMessage)
            ->subject("[Lifna] DNS not yet pointed — {$this->site->custom_domain}")
            ->greeting("Hi {$notifiable->name},")
            ->line("We're still waiting for DNS to point **{$this->site->custom_domain}** at the right Lifna target.")
            ->line('Add this CNAME record at your DNS provider:')
            ->line(sprintf('CNAME %s → %s', $this->site->custom_domain, $target))
            ->line("Once DNS resolves we'll issue an SSL certificate automatically. This usually takes 5–60 minutes.")
            ->action('View site', url("/sites/{$this->site->slug}"));
    }
}
