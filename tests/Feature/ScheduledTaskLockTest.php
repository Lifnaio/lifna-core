<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

test('a task killed by a deploy is not locked out for a whole day', function (): void {
    $frequent = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => $event->withoutOverlapping && preg_match('#^\*(/\d+)? #', $event->expression) === 1)
        // The runner rollout works through every site and may rightly take hours.
        ->reject(fn (Event $event): bool => str_contains((string) $event->command, 'refresh-runner-containers'));

    expect($frequent)->not->toBeEmpty()
        ->and($frequent->max(fn (Event $event): int => $event->expiresAt))->toBeLessThanOrEqual(60);
});
