<?php

namespace App\Http\Controllers\Api\Pilot;

use App\Models\McpGrant;
use App\Models\PreviewRequest;
use App\Services\Mcp\McpCallLog;
use App\Services\PilotApi\PilotApiException;
use App\Services\PilotApi\PilotApiPresenter;
use App\Services\PilotApi\PilotPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** Previews of Pilot's pull requests: reading needs mcp:read, starting one again needs mcp:previews. */
class PreviewController extends PilotApiController
{
    public function __construct(
        private readonly PilotPreviewService $previews,
        private readonly PilotApiPresenter $present,
    ) {}

    public function index(Request $request, string $site): JsonResponse
    {
        try {
            $this->requireScope($request, McpGrant::SCOPE_READ);
            $model = $this->site($request, $site);

            $previews = PreviewRequest::with(['site', 'environment'])
                ->where('site_id', $model->id)
                ->when($request->filled('branch'), fn ($q) => $q->where('branch', $request->string('branch')->toString()))
                ->when($request->filled('pull_request'), fn ($q) => $q->where('pull_request_number', $request->integer('pull_request')))
                ->latest('id')
                ->limit(25)
                ->get();

            return response()->json(['previews' => $previews->map(fn (PreviewRequest $p): array => $this->present->preview($p))->all()]);
        } catch (PilotApiException $e) {
            return $this->error($e);
        }
    }

    public function show(Request $request, string $preview): JsonResponse
    {
        try {
            $this->requireScope($request, McpGrant::SCOPE_READ);

            return response()->json(['preview' => $this->present->preview($this->find($request, $preview, 'view'))]);
        } catch (PilotApiException $e) {
            return $this->error($e);
        }
    }

    public function start(Request $request, string $preview): JsonResponse
    {
        $log = new McpCallLog($this->grant($request), 'pilot_api.start_preview', ['preview' => $preview]);

        try {
            $this->requireScope($request, McpGrant::SCOPE_PREVIEWS);
            $this->throttleWrites($request);

            $model = $this->find($request, $preview, 'update');
            $log->site = $model->site;
            $log->environment = $model->environment;

            $this->previews->start($model, $this->user($request));
            $log->finish('ok');

            return response()->json(['preview' => $this->present->preview($model->refresh())], 202);
        } catch (PilotApiException $e) {
            $log->finish($e->status === 403 || $e->status === 404 ? 'denied' : 'error', $e->getMessage());

            return $this->error($e);
        }
    }

    private function find(Request $request, string $publicId, string $ability): PreviewRequest
    {
        $preview = PreviewRequest::with(['site', 'environment'])->where('public_id', $publicId)->first();
        if (! $preview instanceof PreviewRequest || $preview->site === null) {
            throw new PilotApiException('not_found', 'No such preview is available to this connection.', 404);
        }

        // Re-check through the grant's sites, so another customer's preview id gets the same 404.
        $this->site($request, $preview->site->slug, $ability);

        return $preview;
    }

    private function throttleWrites(Request $request): void
    {
        $key = 'pilot-api-write:' . $this->grant($request)->id;
        if (RateLimiter::tooManyAttempts($key, max(1, config()->integer('lifna.mcp.writes_per_minute', 10)))) {
            throw new PilotApiException('rate_limited', 'Too many preview changes. Try again in ' . RateLimiter::availableIn($key) . ' seconds.', 429);
        }

        RateLimiter::hit($key, 60);
    }
}
