<?php

declare(strict_types=1);

namespace App\Services;

use Cron\CronExpression;

/** Plain-language wording for the cron expressions people pick most, so a schedule reads like a sentence. */
class CronDescription
{
    private const array DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /** The schedules the Add scheduled job form offers, cron expression => wording. */
    public const array PRESETS = [
        '*/5 * * * *' => 'Every 5 minutes',
        '*/15 * * * *' => 'Every 15 minutes',
        '*/30 * * * *' => 'Every 30 minutes',
        '0 * * * *' => 'Every hour, on the hour',
        '0 */6 * * *' => 'Every 6 hours',
        '0 2 * * *' => 'Every day at 02:00',
        '0 2 * * 1' => 'Every Monday at 02:00',
    ];

    public static function describe(string $expression): string
    {
        $expression = trim((string) preg_replace('/\s+/', ' ', $expression));
        if (isset(self::PRESETS[$expression])) {
            return self::PRESETS[$expression];
        }
        $parts = explode(' ', $expression);
        if (count($parts) !== 5) {
            return $expression;
        }
        [$minute, $hour, $day, $month, $weekday] = $parts;
        $isNumber = fn (string $value): bool => preg_match('/^\d+$/', $value) === 1;
        $at = fn (): string => sprintf('%02d:%02d', (int) $hour, (int) $minute);

        return match (true) {
            $expression === '* * * * *' => 'Every minute',
            preg_match('/^\*\/(\d+)$/', $minute, $m) === 1 && $hour === '*' && $day === '*' && $month === '*' && $weekday === '*' => "Every {$m[1]} minutes",
            $isNumber($minute) && $hour === '*' && $day === '*' && $month === '*' && $weekday === '*' => sprintf('Every hour at :%02d', (int) $minute),
            $isNumber($minute) && preg_match('/^\*\/(\d+)$/', $hour, $m) === 1 && $day === '*' && $month === '*' && $weekday === '*' => "Every {$m[1]} hours",
            $isNumber($minute) && $isNumber($hour) && $day === '*' && $month === '*' && $weekday === '*' => 'Every day at ' . $at(),
            $isNumber($minute) && $isNumber($hour) && $day === '*' && $month === '*' && $isNumber($weekday) && (int) $weekday <= 7 => 'Every ' . self::DAYS[(int) $weekday] . ' at ' . $at(),
            $isNumber($minute) && $isNumber($hour) && $isNumber($day) && $month === '*' && $weekday === '*' => "On day {$day} of each month at " . $at(),
            default => $expression,
        };
    }

    /**
     * The next few times an expression runs, dated only when not today, for showing beside the schedule picker.
     *
     * @return list<string>
     */
    public static function nextRuns(string $expression, int $count = 3, string $timezone = 'UTC'): array
    {
        if (! CronExpression::isValidExpression($expression)) {
            return [];
        }
        $runs = [];
        $cron = new CronExpression($expression);
        for ($i = 0; $i < $count; $i++) {
            $run = $cron->getNextRunDate(now(), $i, false, $timezone);
            $runs[] = $run->format($run->format('Y-m-d') === now($timezone)->format('Y-m-d') ? 'H:i' : 'j M H:i');
        }

        return $runs;
    }
}
