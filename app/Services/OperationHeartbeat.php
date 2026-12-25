<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;
use App\Models\Backup;
use App\Models\PilotTask;

/**
 * Shows that the worker running a deploy, backup or security update is still alive while it waits
 * on a Pod. A worker killed by a Lifna update can't record anything itself, so a heartbeat that
 * stops is the only sign.
 */
class OperationHeartbeat
{
    public const int STALE_AFTER_SECONDS = 120;

    private const int BEAT_SECONDS = 15;

    /** @var list<Action|Backup|PilotTask> A deploy takes a backup inside it, so more than one can be running. */
    private array $watched = [];

    private int $lastBeat = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function during(Action|Backup|PilotTask $record, callable $work): mixed
    {
        $this->watched[] = $record;
        try {
            return $work();
        } finally {
            $this->rest();
            array_pop($this->watched);
        }
    }

    public function beat(): void
    {
        if ($this->watched === [] || now()->getTimestamp() - $this->lastBeat < self::BEAT_SECONDS) {
            return;
        }
        $this->lastBeat = now()->getTimestamp();
        $this->write(true);
    }

    /** Work outside a Pod wait has no heartbeat, so a missing one must not look like a dead worker. */
    public function rest(): void
    {
        if ($this->lastBeat === 0) {
            return;
        }
        $this->lastBeat = 0;
        $this->write(false);
    }

    private function write(bool $alive): void
    {
        foreach ($this->watched as $record) {
            $record->newQuery()->whereKey($record->getKey())->update(['heartbeat_at' => $alive ? now() : null]);
        }
    }
}
