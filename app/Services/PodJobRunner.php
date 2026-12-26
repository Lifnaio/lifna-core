<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use Illuminate\Support\Sleep;

/**
 * Runs a Pod job and waits for its outcome, so Pod-hosted environments keep the same
 * synchronous contract callers of SiteProvisioningService already rely on.
 */
class PodJobRunner
{
    private const int POLL_SECONDS = 2;

    // Time for the Pod to notice the job (its poll interval) and report the result.
    private const int PICKUP_GRACE_SECONDS = 60;

    public function __construct(private readonly PodJobService $jobs) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, result: array<string, mixed>, error: string|null, job: PodJob}
     */
    public function run(Server $server, string $operation, array $params, ?Environment $environment = null, int $timeoutSeconds = 600, bool $idempotent = true, int $operationVersion = 1): array
    {
        $job = $this->jobs->dispatch($server, $operation, $params, $environment, $timeoutSeconds, idempotent: $idempotent, operationVersion: $operationVersion);

        return $this->await($job, $timeoutSeconds + self::PICKUP_GRACE_SECONDS);
    }

    /** @return array{success: bool, result: array<string, mixed>, error: string|null, job: PodJob} */
    public function await(PodJob $job, int $waitSeconds): array
    {
        $heartbeat = app(OperationHeartbeat::class);
        try {
            return $this->waitFor($job, $waitSeconds, $heartbeat);
        } finally {
            $heartbeat->rest();
        }
    }

    /** @return array{success: bool, result: array<string, mixed>, error: string|null, job: PodJob} */
    private function waitFor(PodJob $job, int $waitSeconds, OperationHeartbeat $heartbeat): array
    {
        $deadline = now()->addSeconds($waitSeconds);
        $job->refresh();
        $stops = app(QueueJobStopper::class);
        $stopped = null;
        while (! $job->isFinal()) {
            // Only this step is cancelled. The caller sees it fail and cleans up as after any failed step.
            $stop = $stops->claim();
            if ($stop !== null) {
                $stopped = $stop;
                $this->jobs->cancel($job);
                $job->refresh();

                continue;
            }
            if (now()->greaterThanOrEqualTo($deadline)) {
                $this->jobs->cancel($job);
                $job->refresh();

                return [
                    'success' => false,
                    'result' => [],
                    'error' => $stopped ?? "The Pod did not finish {$job->operation} in time.",
                    'job' => $job,
                ];
            }
            $heartbeat->beat();
            Sleep::for(self::POLL_SECONDS)->seconds();
            $job->refresh();
        }

        return [
            'success' => $job->status === 'succeeded',
            'result' => $job->result ?? [],
            'error' => $job->status === 'succeeded' ? null : ($stopped ?? $job->error ?: "The Pod job ended as {$job->status}."),
            'job' => $job,
        ];
    }
}
