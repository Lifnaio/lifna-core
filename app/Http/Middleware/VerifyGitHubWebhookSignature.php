<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyGitHubWebhookSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('lifna.github.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            abort(503, 'GitHub webhook secret not configured.');
        }

        $header = $request->header('X-Hub-Signature-256', '');
        if (! str_starts_with($header, 'sha256=')) {
            abort(401);
        }

        $provided = substr($header, 7);
        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, $provided)) {
            abort(401);
        }

        return $next($request);
    }
}
