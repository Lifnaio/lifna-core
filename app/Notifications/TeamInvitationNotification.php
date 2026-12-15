<?php

namespace App\Notifications;

use App\Models\TeamInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class TeamInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(public TeamInvitation $invitation, private readonly string $token) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $team = $this->invitation->team;
        $inviterName = $this->invitation->inviter()->value('name');
        $inviter = is_string($inviterName) && $inviterName !== '' ? $inviterName : 'A teammate';

        return (new MailMessage)
            ->subject("Join {$team->name} on " . config()->string('app.name'))
            ->greeting('Hi,')
            ->line("{$inviter} invited you to join **{$team->name}** as {$this->invitation->role->label()}.")
            ->action('Accept invitation', route('team-invitations.show', $this->token))
            ->line('The link works for ' . \App\Services\TeamInvitationService::EXPIRES_IN_DAYS . ' days. If you weren\'t expecting it, you can ignore this email.');
    }
}
