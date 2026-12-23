<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PodJob;
use App\Models\Server;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Pod agents on LIFNA_POD_AGENT_VERSION. Each Pod gets a signed agent.upgrade job with the
 * release's checksums; the Pod swaps its own binary and rolls back if the new one can't check in.
 */
class PodAgentUpgradeService
{
    public const string OPERATION = 'agent.upgrade';

    public const string CAPABILITY = 'agent.upgrade@1';

    // Transient failures (a download that timed out) get retried; a rollback means the release is bad.
    private const int MAX_ATTEMPTS = 3;

    private const string TAG = '/\A v\d+\.\d+\.\d+(-[0-9A-Za-z.]+)? \z/x';

    public function __construct(private readonly PodJobService $jobs) {}

    /** The release Pods should run, with "latest" resolved to its tag and never below the minimum; null when it can't be found. */
    public function targetVersion(): ?string
    {
        $target = $this->configuredVersion();
        $minimum = $this->minimumVersion();
        if ($target !== null && $minimum !== null && version_compare(ltrim($minimum, 'v'), ltrim($target, 'v'), '>')) {
            return $minimum;
        }

        return $target;
    }

    /** The oldest agent this Core works with, when one is set. */
    public function minimumVersion(): ?string
    {
        $minimum = config('lifna.pod.agent_minimum_version');

        return is_string($minimum) && preg_match(self::TAG, $minimum) === 1 ? $minimum : null;
    }

    /** Why the target isn't LIFNA_POD_AGENT_VERSION as set, when a pin is older than the minimum. */
    public function pinWarning(): ?string
    {
        $configured = config()->string('lifna.pod.agent_version');
        $target = $this->targetVersion();
        if ($configured === 'latest' || $target === null || $target === $configured) {
            return null;
        }

        return "LIFNA_POD_AGENT_VERSION is {$configured}, older than {$target}, the oldest release this Lifna works with. Using {$target}; set it to latest or {$target} or newer.";
    }

    private function configuredVersion(): ?string
    {
        $configured = config()->string('lifna.pod.agent_version');
        if ($configured !== 'latest') {
            return preg_match(self::TAG, $configured) === 1 ? $configured : null;
        }

        $tag = (string) Cache::remember('lifna.pod.agent_latest_tag', now()->addMinutes(10), function (): string {
            try {
                // GitHub answers /releases/latest with a redirect to /releases/tag/<tag>.
                $location = Http::timeout(10)->withoutRedirecting()->head($this->releaseUrl() . '/latest')->header('Location');
            } catch (\Throwable) {
                return '';
            }

            return preg_match('#/tag/([^/?\#]+)\z#', $location, $m) === 1 ? rawurldecode($m[1]) : '';
        });

        return preg_match(self::TAG, $tag) === 1 ? $tag : null;
    }

    /**
     * SHA-256 of each architecture's binary, from the release's checksums.txt.
     *
     * @return array<string, string>
     */
    public function checksums(string $version): array
    {
        $key = 'lifna.pod.agent_checksums.' . $version;
        /** @var array<string, string>|null $cached */
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(15)->get($this->downloadUrl($version) . '/checksums.txt');
        } catch (\Throwable) {
            return [];
        }
        if (! $response->successful()) {
            return [];
        }
        $sums = [];
        foreach (preg_split('/\R/', $response->body()) ?: [] as $line) {
            if (preg_match('/\A([0-9a-f]{64}) [ *]lifna-pod_linux_(amd64|arm64)\z/', trim($line), $m) === 1) {
                $sums[$m[2]] = $m[1];
            }
        }
        if ($sums !== []) {
            // Published release assets don't change, so the answer can be kept.
            Cache::put($key, $sums, now()->addDay());
        }

        return $sums;
    }

    public function isBehind(Server $server, string $target): bool
    {
        $current = ltrim((string) $server->pod_version, 'v');
        // Someone is testing a local build there; leave it alone.
        if ($current === '' || str_contains($current, '-dev')) {
            return false;
        }

        // Only ever forward: an older release may predate the updater and strand the Pod.
        return version_compare(ltrim($target, 'v'), $current, '>');
    }

    /**
     * Pods that are online and on an older release.
     *
     * @return Collection<int, Server>
     */
    public function behind(string $target): Collection
    {
        return Server::where('provider', '!=', 'local')
            ->whereNull('revoked_at')
            ->whereIn('status', ['active', 'degraded'])
            ->whereNotNull('pod_public_key')
            ->orderBy('id')
            ->get()
            ->filter(fn (Server $server): bool => $this->isBehind($server, $target))
            ->values();
    }

    /**
     * Queues an upgrade for every Pod that is behind and can take one.
     *
     * @return array{target: string|null, dispatched: list<string>, skipped: array<string, string>}
     */
    public function dispatchDue(bool $force = false, ?string $onlySlug = null): array
    {
        $result = ['target' => null, 'dispatched' => [], 'skipped' => []];
        $target = $this->targetVersion();
        if ($target === null) {
            $result['skipped']['*'] = 'LIFNA_POD_AGENT_VERSION has no release to upgrade to.';

            return $result;
        }
        $result['target'] = $target;

        $behind = $this->behind($target);
        if ($onlySlug !== null && ! $behind->contains('slug', $onlySlug)) {
            $result['skipped'][$onlySlug] = $this->whyNotBehind($onlySlug, $target);

            return $result;
        }

        foreach ($behind as $server) {
            if ($onlySlug !== null && $server->slug !== $onlySlug) {
                continue;
            }
            $reason = $this->blocker($server, $target, $force);
            if ($reason !== null) {
                $result['skipped'][$server->slug] = $reason;

                continue;
            }
            $sums = $this->checksums($target);
            if ($sums === []) {
                $result['skipped']['*'] = "Could not read checksums.txt for {$target}.";

                return $result;
            }
            $this->dispatch($server, $target, $sums);
            $result['dispatched'][] = $server->slug;
        }

        return $result;
    }

    /**
     * Checks one Pod from its own heartbeat, so upgrades don't depend on the scheduler running.
     * At most once every five minutes per Pod, and never lets a failure reach the heartbeat.
     */
    public function checkFromHeartbeat(Server $server): void
    {
        if (! config('lifna.pod.auto_upgrade') || ! Cache::add('lifna.pod.upgrade_check.' . $server->id, true, now()->addMinutes(5))) {
            return;
        }
        try {
            $target = $this->targetVersion();
            if ($target === null || ! $this->isBehind($server, $target) || $this->blocker($server, $target, false) !== null) {
                return;
            }
            $sums = $this->checksums($target);
            if ($sums !== []) {
                $this->dispatch($server, $target, $sums);
            }
        } catch (\Throwable $e) {
            Log::warning('Pod agent upgrade check failed', ['server' => $server->slug, 'error' => $e->getMessage()]);
        }
    }

    /** Why the last upgrade to the target release didn't get through, when it failed before the Pod could report it. */
    public function lastJobFailure(Server $server, string $target): ?string
    {
        $job = PodJob::where('server_id', $server->id)->where('operation', self::OPERATION)
            ->where('idempotency_key', 'like', $this->keyPrefix($target) . '%')
            ->latest('id')->first();
        if (! $job instanceof PodJob || ! in_array($job->status, ['failed', 'lost', 'timed_out', 'cancelled'], true)) {
            return null;
        }

        return $job->error ?? $job->status;
    }

    /**
     * The upgrade job in flight for each Pod, keyed by server id.
     *
     * @return Collection<int, PodJob>
     */
    public function inFlight(): Collection
    {
        return PodJob::where('operation', self::OPERATION)
            ->whereIn('status', ['queued', ...PodJob::ACTIVE])
            ->get()
            ->keyBy('server_id');
    }

    /** Why a named Pod isn't among those due an upgrade, so the operator isn't told every Pod is current. */
    private function whyNotBehind(string $slug, string $target): string
    {
        $server = Server::where('slug', $slug)->first();
        $version = $server instanceof Server ? (string) $server->pod_version : '';

        return match (true) {
            ! $server instanceof Server => 'No such Pod.',
            $server->provider === 'local' => 'This is the control plane host, not a Pod.',
            $server->revoked_at !== null => 'Revoked.',
            ! in_array($server->status, ['active', 'degraded'], true) => "It is {$server->status}; upgrades go only to Pods that are checking in.",
            $server->pod_public_key === null => 'It has not enrolled yet.',
            $version === '' || str_contains($version, '-dev') => 'It runs a development build (' . ($version !== '' ? $version : 'unknown version') . '), which is left alone.',
            default => 'Already on v' . ltrim($version, 'v') . "; the target is {$target}.",
        };
    }

    private function blocker(Server $server, string $target, bool $force): ?string
    {
        if (! $server->hasCapabilities([self::CAPABILITY])) {
            return 'Its agent predates automatic upgrades; Re-enrol it once.';
        }
        if ($this->inFlight()->has($server->id)) {
            return 'An upgrade is already under way.';
        }
        // The job finishes before the Pod swaps binaries, and the swap can take minutes to succeed or roll back.
        $handedOver = PodJob::where('server_id', $server->id)->where('operation', self::OPERATION)
            ->where('status', 'succeeded')->where('finished_at', '>', now()->subMinutes(10))->exists();
        if ($handedOver) {
            return 'Waiting for the Pod to restart on the new agent.';
        }
        if ($force) {
            return null;
        }
        $last = $server->agent_upgrade;
        if (is_array($last) && ($last['version'] ?? null) === $target && ($last['status'] ?? null) === 'rolled_back') {
            return "{$target} was rolled back: " . ($last['error'] ?? 'no reason given');
        }
        $attempts = PodJob::where('server_id', $server->id)->where('operation', self::OPERATION)
            ->where('idempotency_key', 'like', $this->keyPrefix($target) . '%')->count();
        if ($attempts >= self::MAX_ATTEMPTS) {
            return "Gave up on {$target} after {$attempts} attempts.";
        }

        return null;
    }

    /** @param array<string, string> $sums */
    private function dispatch(Server $server, string $target, array $sums): PodJob
    {
        $attempt = PodJob::where('server_id', $server->id)->where('operation', self::OPERATION)
            ->where('idempotency_key', 'like', $this->keyPrefix($target) . '%')->count() + 1;
        $job = $this->jobs->dispatch($server, self::OPERATION, [
            'version' => $target,
            'url' => $this->downloadUrl($target),
            'sha256' => $sums,
        ], timeoutSeconds: 900, idempotencyKey: $this->keyPrefix($target) . $attempt);
        Log::info('Pod agent upgrade queued', ['server' => $server->slug, 'from' => $server->pod_version, 'to' => $target]);

        return $job;
    }

    private function keyPrefix(string $target): string
    {
        return "agent-upgrade:{$target}:";
    }

    private function releaseUrl(): string
    {
        return rtrim(config()->string('lifna.pod.agent_release_url'), '/');
    }

    private function downloadUrl(string $version): string
    {
        return $this->releaseUrl() . '/download/' . rawurlencode($version);
    }
}
