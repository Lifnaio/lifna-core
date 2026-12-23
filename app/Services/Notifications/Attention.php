<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationSetting;

/** What needs a person now, after their own choices, with the count their icon shows. */
final readonly class Attention
{
    /**
     * @param  list<Incident>  $incidents
     * @param  list<Incident>  $due  incidents to push now; asking for them claims them
     */
    public function __construct(public NotificationSetting $setting, public array $incidents, public array $due = []) {}

    /** @return array{stream: string, version: int, count: int} */
    public function badge(): array
    {
        return ['stream' => $this->setting->stream, 'version' => $this->setting->badge_version, 'count' => $this->setting->badge_count];
    }
}
