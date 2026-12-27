<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\ServerSizeSchedule;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Tells a server's owner how a planned spell at a bigger size is going, above all when it isn't. */
class ServerSizeScheduleNotification extends Notification
{
    use Queueable;

    public const string MAY_NOT_GO_UP = 'may_not_go_up';

    public const string DELAYED = 'delayed';

    public const string WENT_UP = 'went_up';

    public const string NOT_UP = 'not_up';

    public const string CAME_DOWN = 'came_down';

    public const string STUCK_UP = 'stuck_up';

    public function __construct(public ServerSizeSchedule $schedule, public string $event) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $schedule = $this->schedule;
        $server = $schedule->server->name;
        $up = $schedule->to_server_type;
        $down = $schedule->from_server_type;
        $name = is_string($notifiable->name ?? null) ? $notifiable->name : 'there';
        $ends = "{$schedule->endsLabel()} ({$schedule->zoneLabel()})";

        [$subject, $lines, $problem] = match ($this->event) {
            self::MAY_NOT_GO_UP => ["{$server} may not go up to {$up}", [
                "{$server} is due to go up to {$up} on {$schedule->startsLabel()} ({$schedule->zoneLabel()}), but {$schedule->server->providerLabel()} has none free at the moment.",
                'That often changes within hours, and Lifna will still try at the time you set. To be safe, cancel this one and plan a different size.',
            ], true],
            self::DELAYED => $schedule->status->value === 'up'
                ? ["{$server} is late coming back down", [
                    "{$server} was due to go back to {$down} at {$ends}. It's waiting: {$schedule->note}",
                    'Its sites are still online on the bigger size. Lifna keeps trying every minute, and the bigger size is charged until it comes down.',
                ], true]
                : ["{$server} is late going up to {$up}", [
                    "{$server} was due to go up to {$up} at {$schedule->startsLabel()} ({$schedule->zoneLabel()}). It's waiting: {$schedule->note}",
                    'Its sites are still online on the usual size. Lifna keeps trying every minute. If you can\'t wait, cancel this one and pick another size.',
                ], true],
            self::WENT_UP => ["{$server} is now {$up}", [
                "{$server} went up from {$down} to {$up}, as planned. It goes back to {$down} at {$ends}.",
                'Its sites are offline for a few minutes when it does. You can bring it down sooner, or keep the bigger size, from its Resize page.',
            ], false],
            self::NOT_UP => ["{$server} didn't go up to {$up}", [
                "The move you planned from {$schedule->startsLabel()} ({$schedule->zoneLabel()}) didn't happen, and {$server} is still {$schedule->server->provider_server_type}. {$schedule->note}",
                'Lifna won\'t try this one again. You can pick a size yourself from its Resize page.',
            ], true],
            self::CAME_DOWN => ["{$server} is back to {$down}", [
                "{$server} went back down from {$up} to {$down}, as planned.",
            ], false],
            default => ["{$server} didn't go back to {$down}", [
                "The move back didn't go through, and {$server} is still {$up}. {$schedule->note}",
                'You keep paying for the bigger size until it comes down. Lifna won\'t try again by itself, because each try takes its sites offline. Please move it back from its Resize page.',
            ], true],
        };

        $mail = (new MailMessage)->greeting("Hi {$name},")->subject("[Lifna] {$subject}");
        if ($problem) {
            $mail->error();
        }
        foreach ($lines as $line) {
            $mail->line($line);
        }

        return $mail->action('Open the Resize page', route('servers.size', $schedule->server));
    }
}
