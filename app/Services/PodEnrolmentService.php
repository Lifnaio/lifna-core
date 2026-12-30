<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PodProtocolException;
use App\Models\PodEnrolmentToken;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PodEnrolmentService
{
    public const PROTOCOL_VERSION = '1.0';

    public function __construct(
        private readonly ServerUsageService $usage,
        private readonly ServiceUsageService $serviceUsage,
    ) {}

    public function register(string $name, string $pool = 'shared', ?int $agencyId = null, string $provider = 'manual', ?int $userId = null, ?int $workspaceId = null): Server
    {
        if (! in_array($pool, Server::POOLS, true)) {
            throw new \InvalidArgumentException("Unknown server pool {$pool}.");
        }
        if (! in_array($provider, ['manual', 'hetzner', 'digitalocean', 'ovhcloud'], true)) {
            throw new \InvalidArgumentException("Pod servers cannot use provider {$provider}.");
        }

        return Server::create([
            'name' => $name,
            'slug' => $this->uniqueSlug($name),
            'pool' => $pool,
            'provider' => $provider,
            'status' => 'pending',
            'agency_id' => $agencyId,
            // Set as it is created, so a plan with no room refuses it before anything else happens.
            'user_id' => $userId,
            'workspace_id' => $workspaceId,
        ]);
    }

    /** Returns the plain token once; only its hash is stored. */
    public function issueToken(Server $server, ?User $by = null): string
    {
        if ($server->isLocal()) {
            throw new \InvalidArgumentException('The control-plane host does not enrol as a Pod.');
        }
        if ($server->isRevoked()) {
            throw new \InvalidArgumentException('A revoked server cannot be re-enrolled; register a new one.');
        }

        $plain = 'lpe_' . Str::random(48);
        PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->delete();
        PodEnrolmentToken::create([
            'server_id' => $server->id,
            'created_by' => $by?->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addMinutes(config()->integer('lifna.pod.enrolment_token_ttl_minutes')),
        ]);

        return $plain;
    }

    /**
     * @param  array{public_key: string, pod_version: string, protocol_versions: list<string>, capabilities: list<string>, capacity: array<string, int|float>}  $facts
     */
    public function enrol(string $plainToken, array $facts): Server
    {
        $publicKey = base64_decode($facts['public_key'], true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new PodProtocolException('public_key must be a base64 Ed25519 public key.', 422);
        }
        if (! in_array(self::PROTOCOL_VERSION, $facts['protocol_versions'], true)) {
            throw new PodProtocolException('This Core speaks Pod protocol ' . self::PROTOCOL_VERSION . '.', 426);
        }

        return DB::transaction(function () use ($plainToken, $facts): Server {
            $token = PodEnrolmentToken::where('token_hash', hash('sha256', $plainToken))->lockForUpdate()->first();
            if (! $token instanceof PodEnrolmentToken || $token->used_at !== null || $token->expires_at->isPast()) {
                throw new PodProtocolException('Enrolment token is invalid, used or expired.');
            }
            $server = Server::whereKey($token->server_id)->lockForUpdate()->first();
            if (! $server instanceof Server || $server->isRevoked() || $server->isLocal()) {
                throw new PodProtocolException('Enrolment token is invalid, used or expired.');
            }

            $token->update(['used_at' => now()]);
            $server->update([
                'pod_public_key' => $facts['public_key'],
                'pod_version' => $facts['pod_version'],
                'capabilities' => $facts['capabilities'],
                'capacity' => $facts['capacity'],
                'status' => 'active',
                'last_heartbeat_at' => now(),
            ]);
            Log::info('Pod enrolled', ['server' => $server->slug, 'version' => $facts['pod_version']]);

            return $server;
        });
    }

    public function revoke(Server $server): void
    {
        if ($server->isLocal()) {
            throw new \InvalidArgumentException('The control-plane host cannot be revoked.');
        }

        $server->update(['status' => 'revoked', 'revoked_at' => now(), 'pod_public_key' => null]);
        PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->delete();
        Log::warning('Pod revoked', ['server' => $server->slug]);
    }

    /**
     * @param  array{pod_version: string, capabilities: list<string>, capacity: array<string, int|float>, reboot_required?: bool, agent_upgrade?: array<string, mixed>|null, services?: array<mixed>}  $report
     */
    public function recordHeartbeat(Server $server, array $report): void
    {
        $server->update([
            'pod_version' => $report['pod_version'],
            'capabilities' => $report['capabilities'],
            'capacity' => $report['capacity'],
            'reboot_required' => $report['reboot_required'] ?? false,
            'agent_upgrade' => $report['agent_upgrade'] ?? $server->agent_upgrade,
            'status' => 'active',
            'last_heartbeat_at' => now(),
        ]);
        $this->usage->record($server, $report['capacity']);
        $this->serviceUsage->record($server, $report['services'] ?? []);
    }

    /** @return array{degraded: int, offline: int} */
    public function markStale(): array
    {
        $interval = config()->integer('lifna.pod.heartbeat_interval_seconds');
        $offlineBefore = now()->subSeconds($interval * config()->integer('lifna.pod.offline_after_missed'));
        $degradedBefore = now()->subSeconds($interval * config()->integer('lifna.pod.degraded_after_missed'));

        $pods = Server::where('provider', '!=', 'local')->whereNotNull('pod_public_key');
        $offline = (clone $pods)->whereIn('status', ['active', 'degraded'])
            ->where('last_heartbeat_at', '<', $offlineBefore)
            ->update(['status' => 'offline']);
        $degraded = (clone $pods)->where('status', 'active')
            ->where('last_heartbeat_at', '<', $degradedBefore)
            ->update(['status' => 'degraded']);

        return ['degraded' => $degraded, 'offline' => $offline];
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'pod';
        $slug = $base;
        $n = 2;
        while ($slug === Server::LOCAL_SLUG || Server::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $n++;
        }

        return $slug;
    }
}
