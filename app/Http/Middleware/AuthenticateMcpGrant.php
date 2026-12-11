<?php

namespace App\Http\Middleware;

use App\Models\McpGrant;
use App\Models\User;
use App\Services\Mcp\McpOAuthService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMcpGrant
{
    public function __construct(private readonly McpOAuthService $oauth) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('lifna.mcp.enabled')) {
            abort(404);
        }

        $plain = $request->bearerToken();
        $grant = $plain ? $this->oauth->findGrantForAccessToken($plain) : null;
        $user = $grant?->user;

        if (! $grant instanceof McpGrant || ! $user instanceof User) {
            // RFC 9728: tells the client where to discover the authorization server.
            return response()->json(['error' => 'invalid_token', 'error_description' => 'Sign in to Lifna to continue.'], 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="' . route('mcp.oauth.protected-resource') . '"',
            ]);
        }

        if ($user->isBlocked()) {
            return response()->json(['error' => 'access_denied', 'error_description' => 'This Lifna account is blocked.'], 403);
        }

        $request->attributes->set('mcp_grant', $grant);

        return $next($request);
    }
}
