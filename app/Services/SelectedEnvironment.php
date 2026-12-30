<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The environment someone is working on, for the length of one request. The address always wins (?env= or the
 * environment in the path); the session only fills in for links that name none, such as the way back from a site-wide page.
 */
class SelectedEnvironment
{
    /** Choices the pickers offer that are not one environment. */
    public const array SCOPES = ['all', 'site'];

    // Kept on the request, so it can never outlive it.
    private const string ATTRIBUTE = 'lifna.selected_environment';

    /** Work on this environment for the rest of the request: what the navigation carries to the next page. */
    public function use(Environment $environment): void
    {
        request()->attributes->set(self::ATTRIBUTE, $environment);
    }

    public function for(Site $site): ?Environment
    {
        $selected = request()->attributes->get(self::ATTRIBUTE);

        return $selected instanceof Environment && $selected->site_id === $site->id ? $selected : null;
    }

    /** The chosen environment, or Production when none has been chosen yet. Never a stand-in for one that could not be found. */
    public function orProduction(Site $site): ?Environment
    {
        $environment = $this->for($site) ?? $site->selectableEnvironments()->first();
        if ($environment instanceof Environment) {
            $this->use($environment);
        }

        return $environment;
    }

    /**
     * What a picker lists. A security update's copy is only there while it is the one being looked at.
     *
     * @return Collection<int, Environment>
     */
    public function choices(Site $site): Collection
    {
        $environments = $site->selectableEnvironments();
        $selected = $this->for($site);

        return $selected instanceof Environment && ! $environments->contains('id', $selected->id) ? $environments->push($selected) : $environments;
    }

    /** @return array{env?: string} */
    public function parameters(Site $site): array
    {
        $selected = $this->for($site);

        return $selected instanceof Environment ? ['env' => $selected->slug] : [];
    }

    public function find(Site $site, string $key): ?Environment
    {
        return Environment::query()->where('site_id', $site->id)->where('slug', $key)->first();
    }

    public function remember(Site $site, Environment $environment): void
    {
        request()->session()->put($this->sessionKey($site), $environment->slug);
    }

    public function remembered(Site $site): ?string
    {
        $slug = request()->session()->get($this->sessionKey($site));

        return is_string($slug) ? $slug : null;
    }

    public function forget(Site $site): void
    {
        request()->session()->forget($this->sessionKey($site));
    }

    private function sessionKey(Site $site): string
    {
        return "site_environment.{$site->id}";
    }
}
