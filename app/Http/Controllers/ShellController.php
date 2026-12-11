<?php

namespace App\Http\Controllers;

use App\Exceptions\ShellSessionLimitException;
use App\Models\Site;
use App\Services\ShellSessionStarter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShellController extends Controller
{
    public function __construct(private readonly ShellSessionStarter $starter) {}

    public function start(Request $request, string $slug, string $envSlug): JsonResponse
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        // Opening a shell == full filesystem + drush access. Requires write-level
        // permission, not view, even though the activity feed audits everything.
        $this->authorize('update', $site);

        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        try {
            return response()->json($this->starter->start($request->user(), $env));
        } catch (ShellSessionLimitException $e) {
            return response()->json(['error' => $e->getMessage()], 429);
        }
    }
}
