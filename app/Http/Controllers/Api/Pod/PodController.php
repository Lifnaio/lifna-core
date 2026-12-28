<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pod;

use App\Exceptions\PodProtocolException;
use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Services\PodAgentUpgradeService;
use App\Services\PodEnrolmentService;
use App\Services\PodJobSigner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PodController extends Controller
{
    public function __construct(
        private readonly PodEnrolmentService $enrolment,
        private readonly PodJobSigner $signer,
        private readonly PodAgentUpgradeService $upgrades,
    ) {}

    public function enrol(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:128'],
            'public_key' => ['required', 'string', 'max:128'],
            ...$this->reportRules(),
            'protocol_versions' => ['required', 'array', 'min:1', 'max:10'],
            'protocol_versions.*' => ['string', 'max:16'],
        ]);
        // A Pod enrolled without a job key would only ever send heartbeats, so refuse rather than half-join.
        if (! $this->signer->configured()) {
            return response()->json(['error' => 'Core has no job signing key configured.'], 503);
        }

        try {
            $server = $this->enrolment->enrol($validated['token'], [
                'public_key' => $validated['public_key'],
                'pod_version' => $validated['pod_version'],
                'protocol_versions' => array_values($validated['protocol_versions']),
                'capabilities' => array_values($validated['capabilities']),
                'capacity' => $validated['capacity'],
            ]);
        } catch (PodProtocolException $e) {
            return response()->json(['error' => $e->getMessage()], $e->status);
        }

        return response()->json([
            'server_id' => $server->id,
            'server_slug' => $server->slug,
            'protocol_version' => PodEnrolmentService::PROTOCOL_VERSION,
            'heartbeat_interval_seconds' => config()->integer('lifna.pod.heartbeat_interval_seconds'),
            // Pinned by the Pod at enrolment; it refuses any job not signed by this key.
            'job_signing_public_key' => $this->signer->publicKey(),
            'job_signing_key_id' => $this->signer->keyId(),
        ], 201);
    }

    public function heartbeat(Request $request): JsonResponse
    {
        /** @var Server $server */
        $server = $request->attributes->get('pod_server');
        $validated = $request->validate($this->reportRules());

        $this->enrolment->recordHeartbeat($server, [
            'pod_version' => $validated['pod_version'],
            'capabilities' => array_values($validated['capabilities']),
            'capacity' => $validated['capacity'],
            'reboot_required' => (bool) ($validated['reboot_required'] ?? false),
            'agent_upgrade' => $validated['agent_upgrade'] ?? null,
            'services' => $validated['services'] ?? [],
        ]);

        $this->upgrades->checkFromHeartbeat($server->fresh() ?? $server);

        return response()->json([
            'status' => 'ok',
            'heartbeat_interval_seconds' => config()->integer('lifna.pod.heartbeat_interval_seconds'),
        ]);
    }

    /** @return array<string, list<string>> */
    private function reportRules(): array
    {
        return [
            'pod_version' => ['required', 'string', 'max:32', 'regex:/^[0-9A-Za-z.+-]+$/'],
            'capabilities' => ['present', 'array', 'max:100'],
            'capabilities.*' => ['string', 'max:64', 'regex:/^[a-z0-9_.-]+@[0-9]+$/'],
            'capacity' => ['required', 'array:cpu_cores,load_1m,memory_bytes,memory_used_bytes,disk_bytes,disk_used_bytes,containers'],
            'capacity.cpu_cores' => ['required', 'integer', 'min:1', 'max:1024'],
            'capacity.load_1m' => ['required', 'numeric', 'min:0'],
            'capacity.memory_bytes' => ['required', 'integer', 'min:0'],
            'capacity.memory_used_bytes' => ['required', 'integer', 'min:0'],
            'capacity.disk_bytes' => ['required', 'integer', 'min:0'],
            'capacity.disk_used_bytes' => ['required', 'integer', 'min:0'],
            'capacity.containers' => ['required', 'integer', 'min:0'],
            // Agents before v0.3.0 send neither of these.
            'reboot_required' => ['sometimes', 'boolean'],
            'agent_upgrade' => ['sometimes', 'nullable', 'array:version,from,status,error,finished_at'],
            'agent_upgrade.version' => ['required_with:agent_upgrade', 'string', 'max:32', 'regex:/^v?[0-9A-Za-z.+-]+$/'],
            'agent_upgrade.from' => ['nullable', 'string', 'max:32', 'regex:/^v?[0-9A-Za-z.+-]+$/'],
            'agent_upgrade.status' => ['required_with:agent_upgrade', 'string', 'in:succeeded,failed,rolled_back'],
            'agent_upgrade.error' => ['nullable', 'string', 'max:2000'],
            'agent_upgrade.finished_at' => ['required_with:agent_upgrade', 'integer', 'min:0'],
            // Only in one heartbeat every five minutes. Rows are checked one by one in ServiceUsageService.
            'services' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
