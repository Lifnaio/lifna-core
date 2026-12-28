<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Routing\Middleware\ThrottleRequests as BaseThrottleRequests;

/**
 * An unnamed throttle:N,1 counts every such route together, so harmless requests used up the limit on signing in.
 * Here each route counts alone. Routes share a counter only when they name the same one: throttle:N,1,name.
 */
class ThrottleRequests extends BaseThrottleRequests
{
    #[\Override]
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = '')
    {
        if (is_string($maxAttempts) && $this->limiter->limiter($maxAttempts) !== null) {
            return parent::handle($request, $next, $maxAttempts);
        }

        if ($prefix === '' && $route = $request->route()) {
            $prefix = implode('|', $route->methods()) . ' ' . $route->uri() . ':';
        }

        return parent::handle($request, $next, $maxAttempts, $decayMinutes, $prefix);
    }
}
