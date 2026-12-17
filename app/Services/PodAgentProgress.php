<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PodJob;
use App\Models\Server;
use App\Services\Infrastructure\PodSshReenrolment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where each Pod's agent update has got to, read from the SSH re-enrol flag, the agent.upgrade job
 * and the Pod's own heartbeats, so the servers page can show steps rather than a bare "Re-enrolling…".
 */
class PodAgentProgress
{
    public const array SSH_STEPS = ['Queued', 'Installing over SSH', 'Waiting for check-in'];

    public const array AGENT_STEPS = ['Queued', 'Installing on the Pod', 'Waiting for check-in'];

    // Matches how long PodAgentUpgradeService waits for a Pod to come back on a new agent.
    private const int CHECK_IN_MINUTES = 10;

    public function __construct(private readonly PodSshReenrolment $ssh) {}

    /**
     * @param  Collection<int, Server>  $servers
     * @return Collection<int, array{via: string, version: string|null, step: int, steps: list<string>, percent: int|null, since: int|null}>
     */
    public function forServers(Collection $servers, ?string $target): Collection
    {
        $jobs = PodJob::where('operation', PodAgentUpgradeService::OPERATION)
            ->whereIn('server_id', $servers->map(fn (Server $server): int => $server->id)->all())
            ->where(fn ($query) => $query->whereIn('status', ['queued', ...PodJob::ACTIVE])
                ->orWhere(fn ($query) => $query->where('status', 'succeeded')->where('finished_at', '>', now()->subMinutes(self::CHECK_IN_MINUTES))))
            ->orderByDesc('id')
            ->get()
            ->unique('server_id')
            ->keyBy('server_id');

        return $servers
            ->mapWithKeys(fn (Server $server): array => [$server->id => $this->for($server, $jobs->get($server->id), $target)])
            ->filter();
    }

    /** @return array{via: string, version: string|null, step: int, steps: list<string>, percent: int|null, since: int|null}|null */
    public function for(Server $server, ?PodJob $job, ?string $target): ?array
    {
        $ssh = $this->ssh->state($server);
        if ($ssh !== null) {
            if (is_array($ssh) && is_int($ssh['started_at'] ?? null)) {
                return $this->make('ssh', $target, 1, null, $ssh['started_at']);
            }
            $queued = is_array($ssh) && is_int($ssh['queued_at'] ?? null) ? $ssh['queued_at'] : null;
            $progress = $this->make('ssh', $target, 0, null, $queued);
            // Same threshold PodSshReenrolment::progress() uses, so a job no worker took doesn't look like progress.
            if ($queued !== null && now()->getTimestamp() - $queued > 120) {
                $progress['steps'][0] = 'Waiting for a queue worker';
            }

            return $progress;
        }

        if ($job instanceof PodJob) {
            $version = is_string($job->params['version'] ?? null) ? $job->params['version'] : $target;
            if ($job->status === 'queued') {
                return $this->make('agent', $version, 0, null, $job->created_at?->getTimestamp());
            }
            if (in_array($job->status, PodJob::ACTIVE, true)) {
                return $this->make('agent', $version, 1, $job->progress > 0 ? min(100, $job->progress) : null, ($job->started_at ?? $job->created_at)?->getTimestamp());
            }
            if (! $this->reached($server, $version) && ! $this->gaveUp($server, $version)) {
                return $this->make('agent', $version, 2, null, $job->finished_at?->getTimestamp());
            }

            return null;
        }

        // The installer restarts the agent; the new version only shows once the Pod next checks in.
        $last = $server->agent_upgrade;
        $finished = is_array($last) && is_numeric($last['finished_at'] ?? null) ? (int) $last['finished_at'] : null;
        if (is_array($last) && ($last['via'] ?? null) === 'ssh' && ($last['status'] ?? null) === 'succeeded'
            && $finished !== null && $finished > now()->subMinutes(self::CHECK_IN_MINUTES)->getTimestamp()
            && ! $this->reached($server, $last['version'] ?? null)) {
            return $this->make('ssh', is_string($last['version'] ?? null) ? $last['version'] : $target, 2, null, $finished);
        }

        return null;
    }

    /** @return array{via: string, version: string|null, step: int, steps: list<string>, percent: int|null, since: int|null} */
    private function make(string $via, ?string $version, int $step, ?int $percent, ?int $since): array
    {
        return [
            'via' => $via,
            'version' => $version,
            'step' => $step,
            'steps' => $via === 'ssh' ? self::SSH_STEPS : self::AGENT_STEPS,
            'percent' => $percent,
            'since' => $since,
        ];
    }

    private function reached(Server $server, mixed $version): bool
    {
        return ! is_string($version) || ltrim((string) $server->pod_version, 'v') === ltrim($version, 'v');
    }

    private function gaveUp(Server $server, ?string $version): bool
    {
        $last = $server->agent_upgrade;

        return is_array($last) && ($last['version'] ?? null) === $version
            && in_array($last['status'] ?? null, ['failed', 'rolled_back'], true);
    }

    public static function elapsed(?int $since): string
    {
        if ($since === null) {
            return '';
        }
        $seconds = max(0, Carbon::now()->getTimestamp() - $since);

        return $seconds < 60 ? "{$seconds}s" : intdiv($seconds, 60) . 'm ' . str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT) . 's';
    }
}
