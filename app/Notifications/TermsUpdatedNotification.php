<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class TermsUpdatedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Carbon $deadline) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Lifna's terms are changing on {$this->deadline->format('j F Y')}")
            ->greeting('Hello,')
            ->line('We have rewritten our terms. They now set out what Lifna is responsible for, what you are responsible for, and the service levels we work to.')
            ->line("Please read them and agree by {$this->deadline->format('j F Y')}. After that you need to agree before you can make changes in Lifna.")
            ->line('Your sites keep running either way. If you do not want to agree, you can still export your data, cancel your plan and close your account.')
            ->action('Read and agree', route('terms.review'));
    }
}
