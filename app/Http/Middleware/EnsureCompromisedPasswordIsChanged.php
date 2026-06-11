<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompromisedPasswordIsChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && $request->session()->get('password_change_required') === true) {
            return redirect()->route('account.password.required');
        }

        return $next($request);
    }
}
