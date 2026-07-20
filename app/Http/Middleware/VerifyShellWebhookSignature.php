<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * HMAC-SHA256 verification for incoming shell-broker webhooks.
 * Broker sends X-Lifna-Signature: sha256=<hex>, computed over the raw request body
 * with LIFNA_SHELL_WEBHOOK_SECRET. We compare in constant time and fail closed.
 */
class VerifyShellWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('lifna.shell.webhook_secret');
        if (! $secret) {
            abort(503, 'Shell webhook secret not configured.');
        }

        $header = $request->header('X-Lifna-Signature', '');
        if (! str_starts_with($header, 'sha256=')) {
            abort(401);
        }
        $provided = substr($header, 7);
        $expected = hash_hmac('sha256', $request->getContent(), (string) $secret);

        if (! hash_equals($expected, $provided)) {
            abort(401);
        }

        return $next($request);
    }
}
