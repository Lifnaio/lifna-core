<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\ShellSession;
use App\Services\LogRedactor;
use App\Services\ShellSessionLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Receives session lifecycle events from the Node shell broker. The HMAC middleware
 * has already verified the signature; this controller just maps events onto the
 * ShellSession + Action records.
 *
 * Events:
 *   - connected: PTY established, broker is streaming. Update connected_at.
 *   - ended:     session closed. Includes close_reason + (optional) raw bash history.
 *                We redact the history through LogRedactor BEFORE persisting it,
 *                so secrets typed at the prompt never reach the DB unscrubbed.
 */
class ShellEventController extends Controller
{
    public function __construct(
        private readonly LogRedactor $redactor,
        private readonly ShellSessionLifecycleService $lifecycle,
    ) {}

    public function handle(Request $request)
    {
        $validated = $request->validate([
            'jti' => ['required', 'string', 'max:64'],
            'event' => ['required', 'in:connected,ended'],
            'close_reason' => ['nullable', 'string', 'max:40'],
            'duration_seconds' => ['nullable', 'integer', 'min:0'],
            'bash_history' => ['nullable', 'string', 'max:65536'],
            'exit_code' => ['nullable', 'integer'],
        ]);

        $session = ShellSession::where('jti', $validated['jti'])->first();
        if (! $session) {
            // Don't 404 — leak as little as possible to a possibly-misbehaving broker.
            Log::warning('Shell webhook for unknown jti', ['jti' => $validated['jti']]);

            return response()->json(['ok' => true]);
        }

        if ($validated['event'] === 'connected') {
            $this->lifecycle->connected($session);

            return response()->json(['ok' => true]);
        }

        // ended
        $redacted = $validated['bash_history'] !== null
            ? $this->redactor->redact($validated['bash_history'])
            : null;

        $session->update([
            'ended_at' => now(),
            'duration_seconds' => $validated['duration_seconds'],
            'close_reason' => $validated['close_reason'] ?? 'unknown',
            'history_redacted' => $redacted,
        ]);

        if ($action = $session->action) {
            $duration = $validated['duration_seconds'] ?? 0;
            $logBody = "Session closed ({$session->close_reason}), duration {$duration}s.\n";
            if (isset($validated['exit_code'])) {
                $logBody .= "Command exited with code {$validated['exit_code']}.\n";
            }
            if ($redacted) {
                $logBody .= "\n--- bash history (redacted) ---\n" . $redacted . "\n";
            }
            $action->update(['log' => ($action->log ?? '') . $logBody]);
            $action->succeed("Console session ended ({$session->close_reason}, {$duration}s).");
        }

        return response()->json(['ok' => true]);
    }
}
