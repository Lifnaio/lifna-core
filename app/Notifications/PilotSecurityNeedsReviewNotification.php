<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class PilotSecurityNeedsReviewNotification extends PilotSecurityNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $config = $this->task->changedConfiguration();

        return $this->pilotMail('needs review', [
            'heading' => 'A security update needs your review',
            'intro' => 'Lifna could not finish this security update on its own, so it stopped and is waiting for you.',
            'reason_label' => 'Why the update stopped',
            'reason' => $this->task->needsReviewReason(),
            'notes' => array_values(array_filter([
                $config !== [] ? 'Database updates also changed Drupal configuration, listed below.' : null,
                'Production was not changed.',
            ])),
            'action_text' => 'Open the update run',
        ]);
    }
}
