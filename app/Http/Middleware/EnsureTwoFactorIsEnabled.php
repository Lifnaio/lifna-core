<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\TwoFactorAuthentication;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTwoFactorIsEnabled
{
    public function __construct(private readonly TwoFactorAuthentication $twoFactor) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->hasTwoFactorEnabled() || ! $this->twoFactor->isRequired()) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Set up two-factor authentication to continue.');
        }

        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('account.two-factor.setup');
    }
}
