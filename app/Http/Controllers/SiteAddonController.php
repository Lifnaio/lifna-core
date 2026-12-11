<?php

namespace App\Http\Controllers;

use App\Models\Site;
use App\Services\SiteAddonService;
use Illuminate\Http\RedirectResponse;

class SiteAddonController extends Controller
{
    public function __construct(private readonly SiteAddonService $addons) {}

    public function add(string $slug, string $addon): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $result = $this->addons->add($site, $addon);

        return back()->with($result['level'], $result['message']);
    }

    public function remove(string $slug, string $addon): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('update', $site);

        $result = $this->addons->remove($site, $addon);

        return back()->with($result['level'], $result['message']);
    }
}
