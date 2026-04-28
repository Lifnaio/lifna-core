<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentFailedNotification extends Notification
{
    use Queueable;

    public function __construct(public ?int $amountPence = null, public ?string $invoiceUrl = null) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $msg = (new MailMessage)
            ->error()
            ->subject('[Lifna] Payment failed — please update your card')
            ->greeting("Hi {$notifiable->name},")
            ->line('We tried to charge your card but it was declined.')
            ->line('Please update your payment method to keep your sites running. Without payment we restrict deploys after 7 days and suspend sites after 14 days.')
            ->action('Update billing', url('/account'));

        if ($this->invoiceUrl) {
            $msg->line('You can also pay this invoice directly:')
                ->action('Pay invoice', $this->invoiceUrl);
        }

        return $msg;
    }
}
