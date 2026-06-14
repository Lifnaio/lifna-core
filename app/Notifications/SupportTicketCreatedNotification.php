<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SupportTicketCreatedNotification extends Notification
{
    use Queueable;

    public function __construct(public SupportTicket $ticket) {}

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $ticket = $this->ticket;
        $customer = $ticket->user;
        $type = str($ticket->type)->replace('_', ' ')->title()->toString();

        $mail = (new MailMessage)
            ->subject("[Lifna] New support ticket {$ticket->reference}: {$ticket->subject}")
            ->greeting('New support ticket')
            ->line("{$customer->name} ({$customer->email}) created {$ticket->reference}.")
            ->line("Type: {$type}")
            ->line("Subject: {$ticket->subject}");

        if ($ticket->site) {
            $mail->line("Site: {$ticket->site->name}");
        }

        if ($ticket->environment) {
            $mail->line("Environment: {$ticket->environment->name}");
        }

        return $mail
            ->line($ticket->message)
            ->action('View ticket', route('admin.support.show', $ticket));
    }
}
