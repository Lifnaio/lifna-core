<?php

namespace App\Notifications;

use App\Models\ErrorIssue;
use App\Models\Site;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class ErrorIssueNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ErrorIssue $issue, public bool $regressed = false) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $env = $this->issue->environment()->firstOrFail();
        $site = Site::query()->findOrFail($env->site_id);
        $headline = $this->regressed ? 'A resolved error is happening again' : 'New error';
        $location = $this->issue->file ? "{$this->issue->file}:{$this->issue->line}" : null;

        $mail = (new MailMessage)
            ->error()
            ->subject("[Lifna] {$headline} on {$site->name} / {$env->name}")
            ->greeting("Hi {$notifiable->name},")
            ->line("{$headline} on **{$site->name} / {$env->name}**:")
            ->line('**' . $this->issue->type . '**: ' . Str::limit($this->issue->message, 300));

        if ($location) {
            $mail->line("In `{$location}`");
        }
        if ($commit = $this->issue->shortCommit()) {
            $mail->line("First seen in commit `{$commit}`.");
        }

        return $mail->action('View issue', route('environments.issues.show', [$site->slug, $env->slug, $this->issue->id]));
    }
}
