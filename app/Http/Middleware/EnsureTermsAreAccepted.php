<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Legal\TermsAcceptance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTermsAreAccepted
{
    /** Someone who doesn't agree to new terms must still be able to take their data, stop paying and leave. */
    private const array ALWAYS_OPEN = [
        'account.*', 'support.*', 'exports.*', 'backups.*', 'notifications.*', 'teams.switch',
        'sites.index', 'sites.show', 'sites.backups', 'sites.destroy', 'servers.index', 'servers.show', 'servers.destroy',
        'workspace.billing', 'workspace.billing.*', 'workspace.overview', 'workspace.subscription', 'workspace.subscription.cancel', 'workspace.subscription.cancel.store',
    ];

    public function __construct(private readonly TermsAcceptance $terms) {}

    /** "terms:now" is for pages where something is bought: they ask as soon as a new version is out. */
    public function handle(Request $request, Closure $next, ?string $when = null): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $this->mustAccept($request, $user, $when === 'now')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403, 'Agree to the terms to continue.');
        }
        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('terms.review');
    }

    private function mustAccept(Request $request, User $user, bool $buying): bool
    {
        if ($buying) {
            return $this->terms->isOutstanding($user);
        }

        return $this->terms->blocks($user) && ! ($user->hasAcceptedTerms() && $request->routeIs(...self::ALWAYS_OPEN));
    }
}
