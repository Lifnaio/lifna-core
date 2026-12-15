<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PodProtocolException;
use App\Models\Environment;
use App\Models\PodJob;
use App\Models\Server;
use App\Models\Site;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PodJobService
{
    private const int MAX_LOG_BYTES = 1_000_000;

    public function __construct(private readonly PodJobSigner $signer) {}

    /** @param array<string, mixed> $params */
    public function dispatch(
        Server $server,
        string $operation,
        array $params = [],
        ?Environment $environment = null,
        int $timeoutSeconds = 600,
        ?string $idempotencyKey = null,
        bool $idempotent = true,
        int $operationVersion = 1,
    ): PodJob {
        if ($server->isLocal() || $server->isRevoked()) {
            throw new \InvalidArgumentException("{$server->slug} does not accept Pod jobs.");
        }
        $capability = "{$operation}@{$operationVersion}";
        if (! in_array($capability, $server->capabilities ?? [], true)) {
            throw new \InvalidArgumentException("{$server->slug} has not advertised {$capability}.");
        }
        // Ownership is the placement boundary: a Pod only ever gets jobs for environments it hosts.
        if ($environment instanceof Environment && $environment->server_id !== $server->id) {
            throw new \InvalidArgumentException("Environment {$environment->id} is not hosted on {$server->slug}.");
        }
        // A customer's own Pod runs only that customer's sites, previews included.
        $site = $environment instanceof Environment && $server->isCustomerOwned() ? Site::find($environment->site_id) : null;
        if ($environment instanceof Environment && $server->isCustomerOwned() && (! $site instanceof Site || ! $server->acceptsSite($site))) {
            throw new \InvalidArgumentException("{$server->slug} is dedicated to another customer.");
        }

        $key = $idempotencyKey ?? (string) Str::ulid();
        $existing = PodJob::where('server_id', $server->id)->where('idempotency_key', $key)->first();
        if ($existing instanceof PodJob) {
            return $existing;
        }

        return PodJob::create([
            'job_id' => (string) Str::ulid(),
            'server_id' => $server->id,
            'environment_id' => $environment?->id,
            'operation' => $operation,
            'operation_version' => $operationVersion,
            'params' => $params,
            'idempotency_key' => $key,
            'idempotent' => $idempotent,
            'max_attempts' => $idempotent ? 3 : 1,
            'timeout_seconds' => $timeoutSeconds,
            'expires_at' => now()->addHour(),
        ]);
    }

    /** @return array{envelope: string, signature: string, key_id: string, lease_seconds: int}|null */
    public function lease(Server $server): ?array
    {
        if (! $this->signer->configured()) {
            throw new PodProtocolException('Core has no job signing key configured.', 503);
        }

        $job = DB::transaction(function () use ($server): ?PodJob {
            $job = PodJob::where('server_id', $server->id)
                ->where('status', 'queued')
                ->where('expires_at', '>', now())
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            if (! $job instanceof PodJob) {
                return null;
            }
            $job->update([
                'status' => 'leased',
                'attempt' => $job->attempt + 1,
                'lease_expires_at' => now()->addSeconds($this->leaseSeconds()),
                'last_sequence' => 0,
            ]);

            return $job;
        });

        if (! $job instanceof PodJob) {
            return null;
        }

        $envelope = json_encode([
            'job_id' => $job->job_id,
            'pod_id' => $server->id,
            'operation' => $job->operation,
            'operation_version' => $job->operation_version,
            'environment_id' => $job->environment_id,
            'params' => (object) $job->params,
            'idempotency_key' => $job->idempotency_key,
            'attempt' => $job->attempt,
            'timeout_seconds' => $job->timeout_seconds,
            'issued_at' => now()->getTimestamp(),
            'expires_at' => $job->lease_expires_at?->getTimestamp(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return [
            'envelope' => $envelope,
            'signature' => $this->signer->sign($envelope),
            'key_id' => $this->signer->keyId(),
            'lease_seconds' => $this->leaseSeconds(),
        ];
    }

    /**
     * @param  list<array{level?: string, step?: string, message?: string}>  $logs
     * @return array{cancel: bool}
     */
    public function recordEvent(Server $server, string $jobId, int $sequence, ?int $progress, ?string $step, array $logs): array
    {
        $job = $this->ownedActiveJob($server, $jobId);
        if ($sequence <= $job->last_sequence) {
            // A retried event the Pod already delivered; acknowledge without applying it twice.
            return ['cancel' => $job->cancel_requested_at !== null];
        }

        $redactor = new LogRedactor;
        $lines = '';
        foreach ($logs as $line) {
            $lines .= json_encode([
                'ts' => now()->toIso8601String(),
                'level' => substr((string) ($line['level'] ?? 'info'), 0, 10),
                'step' => substr((string) ($line['step'] ?? $step ?? ''), 0, 100),
                'message' => $redactor->redact(substr((string) ($line['message'] ?? ''), 0, 4000)),
            ], JSON_UNESCAPED_SLASHES) . "\n";
        }
        $log = (string) $job->log;
        if (strlen($log) + strlen($lines) <= self::MAX_LOG_BYTES) {
            $log .= $lines;
        }

        $job->update([
            'status' => 'running',
            'started_at' => $job->started_at ?? now(),
            'last_sequence' => $sequence,
            'progress' => $progress !== null ? max(0, min(100, $progress)) : $job->progress,
            'step' => $step !== null ? substr($step, 0, 255) : $job->step,
            'log' => $log,
            'lease_expires_at' => now()->addSeconds($this->leaseSeconds()),
        ]);

        return ['cancel' => $job->cancel_requested_at !== null];
    }

    /** @param array<string, mixed>|null $result */
    public function complete(Server $server, string $jobId, string $status, ?array $result, ?string $error): PodJob
    {
        if (! in_array($status, ['succeeded', 'failed', 'cancelled', 'timed_out'], true)) {
            throw new PodProtocolException("A Pod cannot report status {$status}.", 422);
        }
        $job = $this->ownedActiveJob($server, $jobId);
        $job->update([
            'status' => $status,
            'result' => $result,
            'error' => $error !== null ? (new LogRedactor)->redact(substr($error, 0, 4000)) : null,
            'progress' => $status === 'succeeded' ? 100 : $job->progress,
            'finished_at' => now(),
            'lease_expires_at' => null,
        ]);

        return $job;
    }

    public function cancel(PodJob $job): void
    {
        if ($job->isFinal()) {
            return;
        }
        if ($job->status === 'queued') {
            $job->update(['status' => 'cancelled', 'cancel_requested_at' => now(), 'finished_at' => now()]);

            return;
        }
        $job->update(['cancel_requested_at' => now()]);
    }

    /** @return array{requeued: int, lost: int, expired: int} */
    public function sweep(): array
    {
        $requeued = 0;
        $lost = 0;
        PodJob::whereIn('status', PodJob::ACTIVE)->where('lease_expires_at', '<', now())->get()
            ->each(function (PodJob $job) use (&$requeued, &$lost): void {
                // A non-idempotent job may have half-run, so it is never retried blindly.
                if ($job->idempotent && $job->attempt < $job->max_attempts && $job->cancel_requested_at === null) {
                    $job->update(['status' => 'queued', 'lease_expires_at' => null]);
                    $requeued++;

                    return;
                }
                $job->update(['status' => 'lost', 'error' => 'The Pod stopped reporting before the job finished.', 'finished_at' => now(), 'lease_expires_at' => null]);
                $lost++;
            });

        $expired = PodJob::where('status', 'queued')->where('expires_at', '<', now())
            ->update(['status' => 'failed', 'error' => 'No Pod picked the job up before it expired.', 'finished_at' => now()]);

        return ['requeued' => $requeued, 'lost' => $lost, 'expired' => $expired];
    }

    private function ownedActiveJob(Server $server, string $jobId): PodJob
    {
        $job = PodJob::where('job_id', $jobId)->where('server_id', $server->id)->first();
        if (! $job instanceof PodJob) {
            throw new PodProtocolException('Unknown job.', 404);
        }
        if (! in_array($job->status, PodJob::ACTIVE, true)) {
            throw new PodProtocolException("Job is {$job->status}.", 409);
        }

        return $job;
    }

    private function leaseSeconds(): int
    {
        return max(config()->integer('lifna.pod.job_lease_seconds'), 30);
    }
}
