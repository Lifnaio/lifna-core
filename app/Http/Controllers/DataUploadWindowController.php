<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\DataTransferRefused;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\DataTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Lets an owner allow uploads to production for an hour, or end that early. */
class DataUploadWindowController extends Controller
{
    public function __construct(private readonly DataTransferService $transfers) {}

    public function store(Request $request, string $slug, int $environment): RedirectResponse
    {
        $env = $this->production($slug, $environment);
        try {
            $this->transfers->allowUploads($env, $this->person($request));
        } catch (DataTransferRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Uploads to {$env->label()} are allowed for the next hour.");
    }

    public function destroy(Request $request, string $slug, int $environment): RedirectResponse
    {
        $env = $this->production($slug, $environment);
        $this->transfers->stopUploads($env, $this->person($request));

        return back()->with('success', "Uploads to {$env->label()} are off.");
    }

    private function production(string $slug, int $environment): Environment
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        // An upload replaces everything the live site holds, so it takes the same right as deleting the site.
        $this->authorize('delete', $site);

        return Environment::where('site_id', $site->id)->where('type', 'production')->findOrFail($environment);
    }

    private function person(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
