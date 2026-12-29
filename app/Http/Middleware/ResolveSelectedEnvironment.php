<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Environment;
use App\Models\Site;
use App\Services\SelectedEnvironment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settles which environment a site page is about before the page runs, so no page has to guess. An environment that is
 * named but can't be found is an error: showing Production instead could send the next deploy, restore or export there.
 */
class ResolveSelectedEnvironment
{
    private const array ENVIRONMENT_PAGES = [
        'deployments.index', 'sites.radar', 'sites.backups', 'exports.create', 'sites.workers.create', 'sites.jobs.create', 'sites.jobs.lifna-cron',
    ];

    private const array ENVIRONMENT_SETTINGS = ['build', 'variables', 'workers'];

    public function __construct(private readonly SelectedEnvironment $selected) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug');
        $site = is_string($slug) && $request->isMethod('GET') ? Site::where('slug', $slug)->first() : null;
        // Someone who may not see the site gets the controller's own refusal, which says nothing about its environments.
        if (! $site instanceof Site || $request->user()?->can('view', $site) !== true) {
            return $next($request);
        }

        $inPath = $request->route('envSlug');
        if (is_string($inPath)) {
            // Pages with the environment in their path have pickers too, and those submit ?env=.
            $picked = $request->query('env');
            if (is_string($picked) && $picked !== '' && ! $this->selected->find($site, $picked) instanceof Environment) {
                return $this->missing($request, $site, $picked);
            }

            return $this->open($request, $next, $site, $inPath);
        }

        $renamed = $this->olderAddress($request, $site);
        if ($renamed instanceof Response) {
            return $renamed;
        }

        $key = $request->query('env');
        if (is_string($key) && $key !== '' && ! in_array($key, SelectedEnvironment::SCOPES, true)) {
            return $this->open($request, $next, $site, $key);
        }

        return $this->continueWithRemembered($request, $next, $site, is_string($key) && $key !== '');
    }

    private function open(Request $request, Closure $next, Site $site, string $key): Response
    {
        $environment = $this->selected->find($site, $key);
        if (! $environment instanceof Environment) {
            return $this->missing($request, $site, $key);
        }
        $this->selected->use($environment);
        if ($this->isPageVisit($request)) {
            $this->selected->remember($site, $environment);
        }

        return $next($request);
    }

    private function continueWithRemembered(Request $request, Closure $next, Site $site, bool $scopeChosen): Response
    {
        $remembered = $this->selected->remembered($site);
        if ($remembered === null) {
            return $next($request);
        }

        $environment = $this->selected->find($site, $remembered);
        $needsOne = ! $scopeChosen && $this->isAboutOneEnvironment($request);
        if (! $environment instanceof Environment) {
            if (! $needsOne) {
                return $next($request);
            }
            $this->selected->forget($site);

            return $this->missing($request, $site, $remembered);
        }

        // Named in the address too, so a refresh, a shared link and the back button all keep it.
        if ($needsOne && ! $environment->isProduction()) {
            return redirect()->to($request->fullUrlWithQuery(['env' => $environment->slug]));
        }
        $this->selected->use($environment);

        return $next($request);
    }

    /** Addresses used ?environment= on Export and ?vars= on Settings before every page agreed on ?env=. */
    private function olderAddress(Request $request, Site $site): ?Response
    {
        foreach (['environment', 'vars'] as $name) {
            $value = $request->query($name);
            if (! is_string($value)) {
                continue;
            }
            if ($value === '') {
                continue;
            }
            if ($name === 'vars' && ! $request->routeIs('sites.settings')) {
                continue;
            }
            $environment = $this->selected->find($site, $value)
                ?? (ctype_digit($value) ? Environment::query()->where('site_id', $site->id)->find((int) $value) : null);
            $tab = $name === 'vars' && ! $request->filled('tab') ? ['tab' => 'variables'] : [];

            return redirect()->to($request->fullUrlWithQuery([$name => null, 'env' => $request->query('env') ?: ($environment->slug ?? $value), ...$tab]));
        }

        return null;
    }

    private function isAboutOneEnvironment(Request $request): bool
    {
        if ($request->routeIs(...self::ENVIRONMENT_PAGES)) {
            return true;
        }

        return $request->routeIs('sites.settings') && in_array($request->query('tab'), self::ENVIRONMENT_SETTINGS, true);
    }

    /** A page left open in another tab keeps polling; only opening a page chooses its environment. */
    private function isPageVisit(Request $request): bool
    {
        return ! $request->expectsJson() && $request->header('Sec-Fetch-Dest', 'document') === 'document';
    }

    private function missing(Request $request, Site $site, string $key): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => 'That environment does not exist on this site.'], 404);
        }

        return response()->view('sites.environment-missing', ['site' => $site, 'missing' => $key], 404);
    }
}
