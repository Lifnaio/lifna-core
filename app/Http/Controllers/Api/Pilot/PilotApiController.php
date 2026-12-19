<?php

namespace App\Http\Controllers\Api\Pilot;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\Site;
use App\Models\User;
use App\Services\PilotApi\PilotApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Shared lookups for the Pilot API: every site goes through the grant's sites and SitePolicy. */
abstract class PilotApiController extends Controller
{
    protected function grant(Request $request): McpGrant
    {
        $grant = $request->attributes->get('mcp_grant');
        abort_unless($grant instanceof McpGrant, 401);

        return $grant;
    }

    protected function user(Request $request): User
    {
        $user = $this->grant($request)->user;
        abort_unless($user instanceof User, 401);

        return $user;
    }

    protected function requireScope(Request $request, string $scope): void
    {
        if (! $this->grant($request)->hasScope($scope)) {
            throw new PilotApiException('insufficient_scope', "This connection was not given {$scope}. Reconnect Lifna in Pilot to allow it.", 403);
        }
    }

    protected function site(Request $request, string $slug, string $ability = 'view'): Site
    {
        $site = $this->grant($request)->sitesQuery()->where('slug', $slug)->first();

        // Same answer for "doesn't exist" and "not yours" so slugs can't be probed.
        if (! $site instanceof Site || ! Gate::forUser($this->user($request))->allows($ability, $site)) {
            throw new PilotApiException('not_found', 'No such site is available to this connection.', 404);
        }

        return $site;
    }

    protected function findEnvironment(Site $site, string $slug): Environment
    {
        $env = Environment::where('site_id', $site->id)->where('slug', $slug)->first();
        if (! $env instanceof Environment) {
            throw new PilotApiException('not_found', "Site {$site->slug} has no environment {$slug}.", 404);
        }

        return $env;
    }

    protected function error(PilotApiException $e): JsonResponse
    {
        return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()] + $e->details, $e->status);
    }
}
