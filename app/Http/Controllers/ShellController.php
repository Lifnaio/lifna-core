<?php

namespace App\Http\Controllers;

use App\Exceptions\ShellSessionLimitException;
use App\Exceptions\ShellUnavailableException;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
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

        $env = Environment::where('site_id', $site->id)->where('slug', $envSlug)->firstOrFail();
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        try {
            return response()->json($this->starter->start($user, $env));
        } catch (ShellSessionLimitException $e) {
            return response()->json(['error' => $e->getMessage()], 429);
        } catch (ShellUnavailableException $e) {
            return response()->json(['error' => $e->getMessage()], 503);
        }
    }
}
