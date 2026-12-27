<?php

namespace App\Http\Middleware;

use App\Services\MarketingPages;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecureResponseHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // The MCP consent form posts to us, then we redirect to the AI client's callback;
        // browsers apply form-action to that redirect too, so the page names its target.
        $formAction = "form-action 'self'";
        $extra = $request->attributes->get('csp_form_action');
        if (is_string($extra) && preg_match('#^[a-z][a-z0-9+.\-]*:(//[A-Za-z0-9.\-\[\]:]+)?$#', $extra)) {
            $formAction .= ' ' . $extra;
        }

        // Only the page with Stripe's card form loads Stripe's script.
        $scripts = "script-src 'self' 'unsafe-inline' https://code.iconify.design https://cdn.jsdelivr.net";
        if ($request->attributes->get('csp_stripe_js') === true) {
            $scripts .= ' https://js.stripe.com https://*.js.stripe.com';
        }

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');
        $response->headers->set('X-Download-Options', 'noopen');
        $response->headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self' https: data: blob:",
            $scripts,
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net",
            "font-src 'self' https://fonts.gstatic.com data:",
            "img-src 'self' data: https:",
            "connect-src 'self' https: wss:",
            "worker-src 'self'",
            "manifest-src 'self'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            $formAction,
        ]));

        // Previews and staging serve real-looking pages; header as well as meta tag so non-HTML responses are covered too.
        // A demo install has already set a stricter value, which stays.
        if (! $response->headers->has('X-Robots-Tag') && ! app(MarketingPages::class)->isCanonicalHost($request->getHost())) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        }

        if ($request->isSecure() && config('app.env') === 'production') {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        return $response;
    }
}
