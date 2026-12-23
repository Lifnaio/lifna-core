<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Action;

/**
 * Shows that the worker running a deploy is still alive while it waits on a Pod. A worker killed
 * by a Lifna update can't record anything itself, so a heartbeat that stops is the only sign.
 */
class DeployHeartbeat
{
    public const int STALE_AFTER_SECONDS = 120;

    private const int BEAT_SECONDS = 15;

    private ?int $actionId = null;

    private int $lastBeat = 0;

    public function watch(Action $action): void
    {
        $this->actionId = $action->id;
        $this->lastBeat = 0;
    }

    public function beat(): void
    {
        if ($this->actionId === null || now()->getTimestamp() - $this->lastBeat < self::BEAT_SECONDS) {
            return;
        }
        $this->lastBeat = now()->getTimestamp();
        Action::whereKey($this->actionId)->update(['heartbeat_at' => now()]);
    }

    /** Work outside a Pod wait has no heartbeat, so a missing one must not look like a dead worker. */
    public function rest(): void
    {
        if ($this->actionId === null || $this->lastBeat === 0) {
            return;
        }
        $this->lastBeat = 0;
        Action::whereKey($this->actionId)->update(['heartbeat_at' => null]);
    }

    public function stop(): void
    {
        $this->rest();
        $this->actionId = null;
    }
}
