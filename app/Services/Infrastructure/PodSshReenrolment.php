<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use App\Services\PodAgentUpgradeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Runs the join command on a server Lifna created, over SSH with Lifna's own key, so an agent too old
 * to upgrade itself can be moved to the current release without anyone pasting into a console.
 */
class PodSshReenrolment
{
    private const int TIMEOUT_SECONDS = 900;

    public function __construct(
        private readonly PodHostService $hosts,
        private readonly PlatformSshKeyService $keys,
        private readonly SshRunner $ssh,
        private readonly PodAgentUpgradeService $upgrades,
    ) {}

    /** Only servers Lifna created at a provider carry Lifna's key; a customer's own server never does. */
    public function canRun(Server $server): bool
    {
        return in_array($server->provider, ['hetzner', 'digitalocean', 'ovhcloud'], true)
            && $server->public_ipv4 !== null
            && ! $server->isRevoked()
            && ! $server->isAwaitingApproval();
    }

    public function running(Server $server): bool
    {
        return Cache::has($this->flag($server));
    }

    /**
     * What the page says while a re-enrol is under way, so a job no worker picked up doesn't look like progress.
     */
    public function progress(Server $server): ?string
    {
        $state = $this->state($server);
        if ($state === null) {
            return null;
        }
        if (! is_array($state)) {
            return 'Re-enrolling…';
        }
        $started = $state['started_at'] ?? null;
        if (is_int($started)) {
            return 'Re-enrolling, running for ' . now()->setTimestamp($started)->diffForHumans(syntax: \Carbon\CarbonInterface::DIFF_ABSOLUTE);
        }
        $queued = is_int($state['queued_at'] ?? null) ? $state['queued_at'] : 0;

        return now()->getTimestamp() - $queued > 120 ? 'Waiting for a queue worker to pick this up' : 'Re-enrolling…';
    }

    /**
     * The raw re-enrol flag: ['queued_at' => ts] until a worker picks it up, then ['started_at' => ts].
     *
     * @return array<mixed>|true|null
     */
    public function state(Server $server): array|bool|null
    {
        $state = Cache::get($this->flag($server));

        return is_array($state) ? $state : ($state === null ? null : true);
    }

    public function markQueued(Server $server): void
    {
        // Long enough to wait for a busy worker, short enough that a lost job stops showing as running.
        Cache::put($this->flag($server), ['queued_at' => now()->getTimestamp()], now()->addMinutes(20));
    }

    public function run(Server $server): void
    {
        $target = $this->upgrades->targetVersion() ?? config()->string('lifna.pod.agent_version');
        Cache::put($this->flag($server), ['started_at' => now()->getTimestamp()], now()->addSeconds(self::TIMEOUT_SECONDS + 60));
        try {
            if (! $this->canRun($server)) {
                throw new ServerProviderException("{$server->name} was not created by Lifna, so it doesn't accept Lifna's SSH key.");
            }
            // pipefail: a failed download piped into bash would otherwise look like success.
            $command = 'set -o pipefail; ' . $this->hosts->joinCommand($server);
            // Trust on first use: the join command carries an enrolment token, so a server that swapped its key must not get it.
            $result = $this->ssh->run((string) $server->public_ipv4, Crypt::decryptString($this->keys->current()->private_key), $command, self::TIMEOUT_SECONDS, $server->ssh_host_key);
            if ($server->ssh_host_key === null) {
                $server->update(['ssh_host_key' => $result['host_key']]);
            }
            Log::info('Pod re-enrolled over SSH', ['server' => $server->slug, 'exit' => $result['exit'], 'host_key' => $result['host_key']]);
            if ($result['exit'] !== 0) {
                throw new ServerProviderException('The installer exited with ' . $result['exit'] . ': ' . $this->tail($result['output']));
            }
            $server->update(['agent_upgrade' => ['version' => $target, 'from' => $server->pod_version, 'status' => 'succeeded', 'via' => 'ssh', 'finished_at' => now()->getTimestamp()]]);
        } catch (\Throwable $e) {
            Log::warning('Pod re-enrol over SSH failed', ['server' => $server->slug, 'error' => $e->getMessage()]);
            $server->update(['agent_upgrade' => ['version' => $target, 'from' => $server->pod_version, 'status' => 'failed', 'via' => 'ssh', 'error' => substr($e->getMessage(), 0, 1000), 'finished_at' => now()->getTimestamp()]]);
        } finally {
            Cache::forget($this->flag($server));
        }
    }

    private function tail(string $output): string
    {
        $lines = array_slice(array_filter(preg_split('/\R/', trim($output)) ?: []), -5);

        return substr(implode(' / ', $lines), -800);
    }

    private function flag(Server $server): string
    {
        return 'lifna.pod.ssh_reenrol.' . $server->id;
    }
}
