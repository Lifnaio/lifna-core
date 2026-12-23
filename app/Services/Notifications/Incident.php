<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\IncidentCategory;

/** One thing that needs a person now. Worked out from the current state each time, so a fixed incident simply stops existing. */
final readonly class Incident
{
    /**
     * @param  string  $key  the same problem keeps the same key; a new failure of the same thing gets a new one
     * @param  string  $group  who it belongs to: personal, team-{id} or agency-{id}
     * @param  string  $subject  the site or server by name
     * @param  string  $anonymous  the same without naming it, for lock screens
     * @param  string  $url  a path in the app
     */
    public function __construct(
        public string $key,
        public IncidentCategory $category,
        public string $group,
        public string $title,
        public string $detail,
        public string $subject,
        public string $anonymous,
        public string $url,
    ) {}
}
