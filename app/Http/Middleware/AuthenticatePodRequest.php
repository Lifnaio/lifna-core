<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\PodProtocolException;
use App\Services\PodRequestVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticatePodRequest
{
    public function __construct(private readonly PodRequestVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $request->attributes->set('pod_server', $this->verifier->verify($request));
        } catch (PodProtocolException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }

        return $next($request);
    }
}
