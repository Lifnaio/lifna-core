<?php

declare(strict_types=1);

namespace App\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A platform API key is about to expire, or already has. */
class ApiKeyExpiringNotification extends Notification
{
    use Queueable;

    public function __construct(
        public string $variable,
        public string $usedFor,
        public CarbonImmutable $expiresAt,
        public int $daysLeft,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->expiresAt->format('j F Y');
        $greeting = is_string($notifiable->name ?? null) ? "Hi {$notifiable->name}," : 'Hi,';
        $when = match (true) {
            $this->daysLeft <= 0 => "expired on {$date}",
            $this->daysLeft === 1 => "expires tomorrow ({$date})",
            default => "expires in {$this->daysLeft} days, on {$date}",
        };

        $message = (new MailMessage)
            ->subject("[Lifna] {$this->variable} {$when}")
            ->greeting($greeting)
            ->line("The key in {$this->variable} {$when}. Lifna uses it for {$this->usedFor}, which stop working without it.")
            ->line("Create a new key, put it in {$this->variable}, update {$this->variable}_EXPIRES_AT to its new expiry date, and redeploy.");

        return $this->daysLeft <= 7 ? $message->error() : $message;
    }
}
