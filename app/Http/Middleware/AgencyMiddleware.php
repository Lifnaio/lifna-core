<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AgencyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->isAgency()) {
            abort(403, 'Agency account required.');
        }

        return $next($request);
    }
}
