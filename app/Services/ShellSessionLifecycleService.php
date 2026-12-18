<?php

namespace App\Services;

use App\Models\ShellSession;
use Illuminate\Support\Facades\DB;

class ShellSessionLifecycleService
{
    public function connected(ShellSession $session): void
    {
        DB::transaction(function () use ($session): void {
            $session = ShellSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($session->ended_at || $session->connected_at) {
                return;
            }

            $session->update(['connected_at' => now()]);
            if ($session->action?->status === 'pending') {
                $session->action->progress(0, 'Console connected.');
            }
        });
    }

    public function expireUnconnected(): int
    {
        // Allow a minute for a connection webhook sent just before token expiry.
        $cutoff = now()->subSeconds(config()->integer('lifna.shell.session_ttl_seconds', 300) + 60);
        $expired = 0;

        ShellSession::whereNull('connected_at')->whereNull('ended_at')
            ->where('issued_at', '<', $cutoff)
            ->eachById(function (ShellSession $candidate) use (&$expired): void {
                DB::transaction(function () use ($candidate, &$expired): void {
                    $session = ShellSession::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
                    if ($session->connected_at || $session->ended_at) {
                        return;
                    }

                    $session->update(['ended_at' => now(), 'close_reason' => 'token_expired_unused']);
                    $action = $session->action;
                    if ($action && in_array($action->status, ['pending', 'running'], true)) {
                        $action->fail('Console connection was not confirmed before the token expired. Close and reopen Console to retry.');
                    }
                    $expired++;
                });
            });

        return $expired;
    }
}
