<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Site;
use App\Models\SupportAccessEvent;
use App\Models\SupportAccessGrant;
use App\Services\SupportAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Where a customer lets Lifna into one site, ends that, and sees what Lifna opened. */
class SupportAccessController extends Controller
{
    public function __construct(private readonly SupportAccess $access) {}

    public function show(string $slug): View
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('view', $site);

        return view('sites.support-access', [
            'site' => $site,
            'grant' => $this->access->activeFor($site),
            'grants' => SupportAccessGrant::query()->where('site_id', $site->id)->with(['grantedBy', 'endedBy'])->latest('id')->limit(10)->get(),
            'events' => SupportAccessEvent::query()->where('site_id', $site->id)->with('user')->latest('id')->paginate(25),
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        // Never the update ability: an administrator helping under a grant has that, and could extend their own access.
        $this->authorize('manageSupportAccess', $site);
        $data = $request->validate([
            'hours' => ['required', 'integer', Rule::in(array_keys(SupportAccess::DURATIONS))],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $hours = (int) $data['hours'];
        $this->access->grant($site, $this->signedInUser($request), $hours, $data['note'] ?? null);

        return to_route('sites.support-access', $site->slug)
            ->with('success', "Lifna support can open {$site->name} for " . SupportAccess::DURATIONS[$hours] . '.');
    }

    public function destroy(Request $request, string $slug): RedirectResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        $this->authorize('manageSupportAccess', $site);
        $this->access->end($site, $this->signedInUser($request));

        return to_route('sites.support-access', $site->slug)->with('success', "Lifna support can no longer open {$site->name}.");
    }
}
