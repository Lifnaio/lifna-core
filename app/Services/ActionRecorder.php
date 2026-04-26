<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

/**
 * Thin helper that opens an Action row, lets callers track progress, and closes it.
 * Used by deploy, sync, cache-clear, backup, etc. so the UI has a single timeline.
 */
class ActionRecorder
{
    public function start(string $type, ?Site $site, ?Environment $env, ?User $user, string $message = ''): Action
    {
        return Action::create([
            'site_id' => $site?->id ?? $env?->site_id,
            'environment_id' => $env?->id,
            'user_id' => $user?->id,
            'type' => $type,
            'status' => 'running',
            'progress' => 0,
            'message' => $message,
            'log' => '[' . now()->toTimeString() . '] ' . $message . "\n",
            'started_at' => now(),
        ]);
    }
}
