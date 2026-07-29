<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\CdnPurgeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CdnPurgeController extends Controller
{
    public function __construct(private readonly CdnPurgeService $cdnPurge) {}

    public function store(Request $request, Site $site): JsonResponse
    {
        if (! $site->validCdnPurgeToken($request->bearerToken())) {
            abort(403);
        }

        $result = $this->cdnPurge->purgeSite($site);
        if (! $result['success']) {
            return response()->json(['message' => $result['message']], 502);
        }

        return response()->json([
            'message' => $result['message'],
            'attempted' => $result['attempted'],
        ]);
    }
}
