<?php

declare(strict_types=1);

namespace App\Enums;

enum SizeScheduleStatus: string
{
    case Scheduled = 'scheduled';
    case GoingUp = 'going_up';
    case Up = 'up';
    case GoingDown = 'going_down';
    case Finished = 'finished';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
    // The server is still at the bigger, dearer size and someone has to move it back by hand.
    case StuckUp = 'stuck_up';

    /** @return list<self> */
    public static function open(): array
    {
        return [self::Scheduled, self::GoingUp, self::Up, self::GoingDown];
    }

    /** @return list<self> */
    public static function underWay(): array
    {
        return [self::GoingUp, self::Up, self::GoingDown];
    }

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'Planned',
            self::GoingUp => 'Going up',
            self::Up => 'Bigger size on',
            self::GoingDown => 'Going back down',
            self::Finished => 'Done',
            self::Cancelled => 'Cancelled',
            self::Failed => 'Didn\'t go up',
            self::StuckUp => 'Didn\'t come down',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::Scheduled, self::GoingUp, self::GoingDown => 'info',
            self::Up => 'success',
            self::Failed, self::StuckUp => 'danger',
            default => 'neutral',
        };
    }
}
