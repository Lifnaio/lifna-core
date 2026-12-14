<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Services\ErrorTrackingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ErrorIngestController extends Controller
{
    private const int MAX_BODY_BYTES = 262144;

    public function __construct(private readonly ErrorTrackingService $errors) {}

    public function store(Request $request, Environment $environment): JsonResponse
    {
        if (! $this->errors->enabled()) {
            abort(404);
        }

        if (! $environment->validErrorTrackingKey($request->bearerToken())) {
            abort(403);
        }

        if (strlen((string) $request->getContent()) > self::MAX_BODY_BYTES) {
            abort(413);
        }

        $payload = $request->validate([
            'type' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:20000'],
            'file' => ['nullable', 'string', 'max:1024'],
            'line' => ['nullable', 'integer', 'min:0'],
            'frames' => ['nullable', 'array', 'max:100'],
            'user_hash' => ['nullable', 'string', 'max:64'],
            'request' => ['nullable', 'array'],
            'runtime' => ['nullable', 'array'],
        ]);

        $issue = $this->errors->ingest($environment, $payload);

        return response()->json(['accepted' => $issue instanceof \App\Models\ErrorIssue], 202);
    }
}
