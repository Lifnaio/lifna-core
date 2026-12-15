<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Services\PerformanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PerformanceIngestController extends Controller
{
    private const int MAX_BODY_BYTES = 1048576;

    public function __construct(private readonly PerformanceService $performance) {}

    public function store(Request $request, Environment $environment): JsonResponse
    {
        if (! $this->performance->enabled()) {
            abort(404);
        }

        if (! $environment->validPerformanceKey($request->bearerToken())) {
            abort(403);
        }

        $body = (string) $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            abort(413);
        }

        $kept = $this->performance->ingest($environment, $body);
        if ($kept === null) {
            abort(429);
        }

        return response()->json(['accepted' => $kept], 202);
    }
}
