<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\Environment;
use App\Models\Site;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A live site stopped answering, or is answering again. */
class SiteDownNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Environment $environment,
        public bool $recovered = false,
        public ?CarbonInterface $downSince = null,
        public ?string $reason = null,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $site = Site::withTrashed()->findOrFail($this->environment->site_id);
        $url = $site->main_url;
        $greeting = is_string($notifiable->name ?? null) ? "Hi {$notifiable->name}," : 'Hi,';
        $radar = route('sites.radar', [$site->slug, 'env' => $this->environment->slug]);

        if ($this->recovered) {
            $mail = (new MailMessage)
                ->success()
                ->subject("[Lifna] Back up: {$site->name}")
                ->greeting($greeting)
                ->line("{$site->name} is answering again at {$url}.");
            if ($this->downSince instanceof CarbonInterface) {
                $mail->line('It was down for ' . $this->downSince->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE, false, 2) . '.');
            }

            return $mail->action('Open Radar', $radar);
        }

        $mail = (new MailMessage)
            ->error()
            ->subject("[Lifna] Down: {$site->name}")
            ->greeting($greeting)
            ->line("{$site->name} is not responding at {$url}. It has failed our checks for over a minute.");
        if ($this->reason !== null) {
            $mail->line($this->reason);
        }

        return $mail
            ->line('Recent errors, deploys and logs are on Radar. If you deployed just now, the deploy is the first place to look.')
            ->action('Open Radar', $radar)
            ->line("We'll email you again when it's back up.");
    }
}
