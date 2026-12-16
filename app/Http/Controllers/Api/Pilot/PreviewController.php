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
use Illuminate\Support\Facades\Validator;

/** Branch previews for Lifna Pilot: reading needs mcp:read, starting and removing need mcp:previews. */
class PreviewController extends PilotApiController
{
    public function __construct(
        private readonly PilotPreviewService $previews,
        private readonly PilotApiPresenter $present,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $log = new McpCallLog($this->grant($request), 'pilot_api.request_preview', $request->only(['site', 'branch', 'commit_sha', 'repository', 'task_id']));

        try {
            $this->requireScope($request, McpGrant::SCOPE_PREVIEWS);
            $this->throttleWrites($request);

            $validator = Validator::make($request->all(), [
                'site' => ['required', 'string', 'max:63'],
                'branch' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_\-\/\.]+$/', 'not_regex:/\.\./'],
                'commit_sha' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/i'],
                'repository' => ['nullable', 'string', 'max:255'],
                'task_id' => ['nullable', 'string', 'max:100'],
            ]);
            if ($validator->fails()) {
                throw new PilotApiException('invalid_request', $validator->errors()->first(), 422);
            }

            $site = $this->site($request, $request->string('site')->toString(), 'update');
            $log->site = $site;

            $preview = $this->previews->request(
                $this->grant($request),
                $this->user($request),
                $site,
                $request->string('branch')->toString(),
                $request->filled('commit_sha') ? $request->string('commit_sha')->lower()->toString() : null,
                $request->filled('repository') ? $request->string('repository')->toString() : null,
                $request->filled('task_id') ? $request->string('task_id')->toString() : null,
            );
            $log->environment = $preview->environment;
            $log->finish('ok');

            return response()->json(['preview_id' => $preview->public_id, 'preview' => $this->present->preview($preview->refresh())], 202);
        } catch (PilotApiException $e) {
            $log->finish($e->status === 403 || $e->status === 404 ? 'denied' : 'error', $e->getMessage());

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

    public function destroy(Request $request, string $preview): JsonResponse
    {
        $log = new McpCallLog($this->grant($request), 'pilot_api.remove_preview', ['preview' => $preview]);

        try {
            $this->requireScope($request, McpGrant::SCOPE_PREVIEWS);
            $this->throttleWrites($request);

            $model = $this->find($request, $preview, 'update');
            $log->site = $model->site;
            $log->environment = $model->environment;

            $this->previews->remove($model, $this->user($request));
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
