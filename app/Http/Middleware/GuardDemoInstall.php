<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Demo\DemoMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a demo install: nothing is indexed, and someone who is not signed in only reaches sign-in and
 * the pages it links to. Public sign-up stays closed unless LIFNA_DEMO_REGISTRATION is on.
 */
class GuardDemoInstall
{
    private const array GUEST_ROUTES = [
        'login', 'login.post', 'password.request', 'password.email', 'password.reset', 'password.store',
        'two-factor.challenge', 'two-factor.challenge.store', 'terms', 'privacy', 'robots', 'team-invitations.show',
    ];

    private const array REGISTRATION_ROUTES = [
        'register', 'register.post', 'register.sent', 'register.complete', 'register.complete.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! DemoMode::enabled()) {
            return $next($request);
        }

        $name = $request->route()?->getName();
        $isRegistration = in_array($name, self::REGISTRATION_ROUTES, true);

        if ($request->user() === null) {
            if ($isRegistration && ! DemoMode::registrationOpen()) {
                $response = redirect()->route('login')->with('error', 'Sign-up is closed on this preview. Sign in with a test account.');
            } elseif (! $isRegistration && ! in_array($name, self::GUEST_ROUTES, true)) {
                $response = redirect()->guest(route('login'));
            }
        }

        $response ??= $next($request);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');

        return $response;
    }
}
