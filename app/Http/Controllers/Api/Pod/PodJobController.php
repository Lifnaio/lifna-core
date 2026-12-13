<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pod;

use App\Exceptions\PodProtocolException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\PodJobService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PodJobController extends Controller
{
    public function __construct(private readonly PodJobService $jobs) {}

    public function lease(Request $request): JsonResponse
    {
        try {
            $lease = $this->jobs->lease($this->server($request));
        } catch (PodProtocolException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }

        return response()->json([
            'job' => $lease,
            'poll_seconds' => config()->integer('lifna.pod.job_poll_seconds'),
        ]);
    }

    public function event(Request $request, string $jobId): JsonResponse
    {
        $validated = $request->validate([
            'sequence' => ['required', 'integer', 'min:1'],
            'progress' => ['nullable', 'integer', 'min:0', 'max:100'],
            'step' => ['nullable', 'string', 'max:255'],
            'logs' => ['present', 'array', 'max:200'],
            'logs.*.level' => ['required', 'string', 'in:debug,info,warn,error'],
            'logs.*.step' => ['nullable', 'string', 'max:100'],
            'logs.*.message' => ['required', 'string', 'max:4000'],
        ]);

        try {
            $answer = $this->jobs->recordEvent(
                $this->server($request),
                $jobId,
                (int) $validated['sequence'],
                isset($validated['progress']) ? (int) $validated['progress'] : null,
                $validated['step'] ?? null,
                array_values($validated['logs']),
            );
        } catch (PodProtocolException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }

        return response()->json($answer);
    }

    public function complete(Request $request, string $jobId): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', 'in:succeeded,failed,cancelled,timed_out'],
            'result' => ['nullable', 'array'],
            'error' => ['nullable', 'string', 'max:4000'],
        ]);

        try {
            $job = $this->jobs->complete($this->server($request), $jobId, $validated['status'], $validated['result'] ?? null, $validated['error'] ?? null);
        } catch (PodProtocolException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }

        return response()->json(['status' => $job->status]);
    }

    private function server(Request $request): Server
    {
        $server = $request->attributes->get('pod_server');
        if (! $server instanceof Server) {
            throw new PodProtocolException('Unauthenticated Pod.');
        }

        return $server;
    }
}
