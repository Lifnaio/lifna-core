<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\IncidentCategory;

/** The wording of a push. Lock screens are public, so it never carries logs, hostnames, addresses or advisory details. */
class IncidentMessage
{
    /**
     * @param  non-empty-list<Incident>  $incidents
     * @return array{title: string, body: string, tag: string, url: string, badge: array{stream: string, version: int, count: int}}
     */
    public static function for(Attention $attention, array $incidents): array
    {
        $first = $incidents[0];
        $message = count($incidents) === 1
            ? [
                'title' => $first->title,
                'body' => ($attention->setting->show_names ? $first->subject : $first->anonymous) . ': ' . lcfirst($first->detail),
                'tag' => str_replace(':', '-', $first->key),
                'url' => $first->url,
            ]
            : [
                // Several at once usually share a cause, so they arrive as one.
                'title' => count($incidents) . ' things need your attention',
                'body' => implode(', ', array_unique(array_map(fn (Incident $incident): string => $incident->title, $incidents))) . '.',
                'tag' => 'incidents',
                'url' => route('account.show', ['tab' => 'notifications'], false),
            ];

        return [
            'title' => mb_strimwidth($message['title'], 0, 80, '…'),
            'body' => mb_strimwidth($message['body'], 0, 180, '…'),
            'tag' => $message['tag'],
            'url' => $message['url'],
            'badge' => $attention->badge(),
        ];
    }

    /** @param  list<Incident>  $incidents */
    public static function urgency(array $incidents): string
    {
        foreach ($incidents as $incident) {
            if (in_array($incident->category, [IncidentCategory::Availability, IncidentCategory::Infrastructure], true)) {
                return 'high';
            }
        }

        return 'normal';
    }
}
