<?php

namespace App\Http\Middleware;

use App\Models\LocalAccessToken;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateCliToken
{
    public function __construct(private readonly LocalAccessTokenService $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $token = $plain ? $this->tokens->findValidCliToken($plain, LocalAccessTokenService::ABILITY_READ) : null;

        $user = $token?->user;
        if (! $token instanceof LocalAccessToken || ! $user instanceof User) {
            return response()->json(['error' => 'Not signed in, or your session expired. Run `lifna login`.'], 401);
        }

        if ($user->isBlocked()) {
            return response()->json(['error' => 'This account has been blocked. Please contact Lifna support.'], 403);
        }

        // Policies and $request->user() then work exactly as they do for the web UI.
        Auth::setUser($user);
        $request->attributes->set('cli_token', $token);

        return $next($request);
    }
}
