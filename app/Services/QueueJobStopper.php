<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\JobStoppedException;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Jobs\ProcessDeletionJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\PodJob;
use App\Models\User;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Stops queued jobs. Workers run on other machines, so a running one can't be killed from here: it is
 * asked to stop, and does so at its current or next step on a Pod.
 */
class QueueJobStopper
{
    // A live worker checks every couple of seconds while it waits on a Pod.
    public const int ANSWER_SECONDS = 120;

    private const int REQUEST_HOURS = 2;

    private ?string $currentUuid = null;

    private ?string $claimedRequest = null;

    public function __construct(private readonly QueueBacklog $backlog, private readonly PodJobService $podJobs) {}

    /**
     * Stops a job, or asks its worker to. Returns what happened, for the admin to read.
     *
     * @throws JobStoppedException when it must not be stopped
     */
    public function stop(string $uuid, User $admin): string
    {
        $entry = $this->backlog->find($uuid);
        if ($entry === null) {
            return 'That job has already finished.';
        }
        $data = $this->dataOf($entry['payload']);
        $class = $data['commandName'] ?? null;
        if ($class === ProcessDeletionJob::class) {
            throw new JobStoppedException('Deletions can’t be stopped here, because a half-finished one leaves personal data behind.');
        }
        $action = $this->actionOf($data);
        if ($entry['state'] === 'taken' && $action instanceof Action && $this->isChangingSite($action)) {
            throw new JobStoppedException('This deploy is already changing the site, so it can’t be stopped safely. If its worker has died, Lifna closes it within a few minutes.');
        }

        // Customers see this on their site, so it doesn't name the admin.
        $reason = 'Stopped by Lifna.';
        Log::info('[QUEUE] Admin stopped a job', ['uuid' => $uuid, 'job' => $class, 'state' => $entry['state'], 'user_id' => $admin->id]);

        if ($entry['state'] === 'taken' && ! $this->canClear($uuid)) {
            $this->cancelSecurityUpdate($data, $admin);
            Cache::put($this->key($uuid), ['id' => (string) Str::uuid(), 'reason' => $reason, 'at' => now()->getTimestamp(), 'answered' => false], now()->addHours(self::REQUEST_HOURS));

            return 'Asked the worker to stop. It stops at its current step on the Pod, then cleans up.';
        }

        if (! $this->backlog->remove($entry)) {
            return 'A worker picked the job up just now. Press Stop again to stop it there.';
        }
        $this->cancelSecurityUpdate($data, $admin);
        $this->settle($data, $uuid, $reason);

        return $entry['state'] === 'taken' ? 'Job cleared. Its worker never answered, so check the site before running it again.' : 'Job stopped before it started.';
    }

    /** @throws JobStoppedException when it must not be stopped */
    public function stopPodJob(PodJob $job, User $admin): string
    {
        if ($job->isFinal()) {
            return 'That job has already finished.';
        }
        if ($job->operation === PodAgentUpgradeService::OPERATION) {
            throw new JobStoppedException('A Pod’s own upgrade can’t be stopped, because it could leave the Pod offline.');
        }
        $deploying = $job->environment_id !== null && Action::where('environment_id', $job->environment_id)
            ->where('type', 'deploy')->where('status', 'running')->get()
            ->contains(fn (Action $action): bool => $this->isChangingSite($action));
        if ($deploying) {
            throw new JobStoppedException('A deploy is already changing this site, so its steps can’t be stopped safely.');
        }
        $waiting = $job->status === 'queued';
        Log::info('[QUEUE] Admin stopped a Pod job', ['job_id' => $job->job_id, 'operation' => $job->operation, 'user_id' => $admin->id]);
        $this->podJobs->cancel($job);

        return $waiting ? 'Pod job stopped before it started.' : 'Asked the Pod to stop. It stops the next time it reports in.';
    }

    /** @return 'stopping'|'unanswered'|null null when nobody asked, or the worker answered and carried on */
    public function status(string $uuid): ?string
    {
        $request = $this->request($uuid);
        if ($request === null) {
            return null;
        }
        if (now()->getTimestamp() - $request['at'] < self::ANSWER_SECONDS) {
            return 'stopping';
        }

        return $request['answered'] ? null : 'unanswered';
    }

    public function started(Job $job): void
    {
        // A job run inside another one is part of it, so the outer job stays the one to stop.
        if ($job->getConnectionName() === 'sync') {
            return;
        }
        $this->currentUuid = $job->uuid();
        $this->claimedRequest = null;
    }

    public function finished(Job $job): void
    {
        if (! $this->wasStopped($job)) {
            return;
        }
        $reason = $this->request((string) $job->uuid())['reason'] ?? 'Stopped.';
        // A job that puts itself back for another go would otherwise undo the stop.
        if ($job->isReleased() && ($entry = $this->backlog->find((string) $job->uuid())) !== null && $this->backlog->remove($entry)) {
            $this->settle($this->dataOf($entry['payload']), (string) $job->uuid(), $reason);
        }
        $this->currentUuid = null;
    }

    public function failed(Job $job, \Throwable $exception): void
    {
        if ($this->wasStopped($job) && ! $job->hasFailed() && ! $job->isDeletedOrReleased()) {
            // Fail it now, or its remaining tries would run it again.
            $job->fail($exception);
        }
    }

    /** The reason to stop this worker's current job, given once per request so its clean-up steps still run. */
    public function claim(): ?string
    {
        if ($this->currentUuid === null) {
            return null;
        }
        $request = $this->request($this->currentUuid);
        if ($request === null || $request['id'] === $this->claimedRequest) {
            return null;
        }
        $this->claimedRequest = $request['id'];
        Cache::put($this->key($this->currentUuid), [...$request, 'answered' => true], now()->addHours(self::REQUEST_HOURS));

        return $request['reason'];
    }

    private function wasStopped(Job $job): bool
    {
        return $this->claimedRequest !== null && $job->getConnectionName() !== 'sync' && $job->uuid() === $this->currentUuid;
    }

    private function canClear(string $uuid): bool
    {
        return $this->status($uuid) === 'unanswered';
    }

    private function isChangingSite(Action $action): bool
    {
        return $action->type === 'deploy' && $action->isRunning() && ($action->metadata['changing_site'] ?? false) === true;
    }

    /** @param array<string, mixed> $data */
    private function cancelSecurityUpdate(array $data, User $admin): void
    {
        if (($data['commandName'] ?? null) !== PreparePilotSecurityUpdateJob::class) {
            return;
        }
        $task = PilotTask::find($this->idIn($data, 'taskId'));
        if ($task instanceof PilotTask && $task->state->isWorking()) {
            app(PilotSecurityService::class)->cancel($task, $admin);
        }
    }

    /**
     * Closes what the job left open, as if its worker had reported the failure.
     *
     * @param  array<string, mixed>  $data
     */
    private function settle(array $data, string $uuid, string $reason): void
    {
        try {
            app(CallQueuedHandler::class)->failed($data, new JobStoppedException($reason), $uuid);
        } catch (\Throwable $e) {
            // A job for something since deleted can't be loaded, and has nothing left to close.
            Log::warning('[QUEUE] Could not run a stopped job’s own clean-up', ['uuid' => $uuid, 'error' => $e->getMessage()]);
        }

        $action = $this->actionOf($data);
        if (! $action instanceof Action || ! $action->isRunning()) {
            return;
        }
        $action->fail($reason);
        $env = $action->environment;
        if ($env instanceof Environment && in_array($env->status, ['syncing', 'deploying', 'provisioning'], true)) {
            $env->update(['status' => blank($env->server_path) ? 'failed' : 'active', 'health_message' => $reason]);
        }
        if ($action->type === 'provision' && $action->site?->status === 'provisioning') {
            $action->site->update(['status' => 'failed']);
        }
    }

    /** @param array<string, mixed> $data */
    private function actionOf(array $data): ?Action
    {
        return Action::find($this->idIn($data, 'actionId'));
    }

    /** @param array<string, mixed> $data */
    private function idIn(array $data, string $property): ?int
    {
        $command = $data['command'] ?? null;

        return is_string($command) && preg_match('/' . $property . '";i:(\d+);/', $command, $m) === 1 ? (int) $m[1] : null;
    }

    /** @return array<string, mixed> */
    private function dataOf(string $payload): array
    {
        $data = data_get(json_decode($payload, true), 'data');

        return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /** @return array{id: string, reason: string, at: int, answered: bool}|null */
    private function request(string $uuid): ?array
    {
        $request = Cache::get($this->key($uuid));

        return is_array($request) && is_string($request['id'] ?? null) && is_string($request['reason'] ?? null) && is_int($request['at'] ?? null)
            ? ['id' => $request['id'], 'reason' => $request['reason'], 'at' => $request['at'], 'answered' => ($request['answered'] ?? false) === true]
            : null;
    }

    private function key(string $uuid): string
    {
        return "queue-stop:{$uuid}";
    }
}
