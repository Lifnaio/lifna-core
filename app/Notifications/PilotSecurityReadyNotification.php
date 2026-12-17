<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;

class PilotSecurityReadyNotification extends PilotSecurityNotification
{
    public function toMail(object $notifiable): MailMessage
    {
        $major = $this->task->majorUpgrades() !== [];

        return $this->pilotMail($major ? 'major upgrade needs careful review' : 'ready for review', [
            'heading' => 'A security update is ready for review',
            'intro' => 'Lifna prepared and tested this security update. It needs a person to review and merge it.',
            'reason_label' => 'Why it needs review',
            'reason' => $this->reviewReason(),
            'notes' => [
                'CI: ' . str($this->task->ci_status ?: 'not configured')->headline(),
                'The preview environment is paused. You can start it from the update run page.',
                'This update has not been deployed to production.',
            ],
            'action_text' => 'Open the update run',
        ]);
    }

    private function reviewReason(): string
    {
        $event = $this->task->events()
            ->whereIn('type', ['auto_merge_skipped', 'auto_merge_failed'])
            ->latest('id')
            ->value('message');

        if (is_string($event) && $event !== '') {
            return $event;
        }

        return $this->task->ci_status === 'passed'
            ? 'The pull request could not be merged automatically.'
            : 'Lifna only merges automatically when repository CI passes, and no CI result was available.';
    }
}
