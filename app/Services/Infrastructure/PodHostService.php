<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Jobs\FinishOvhServerJob;
use App\Models\Server;
use App\Models\Site;
use App\Services\PodAgentUpgradeService;
use App\Services\PodEnrolmentService;
use App\Services\PodJobSigner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Creates and destroys provider-managed Pod hosts. A created host joins Core by itself on first
 * boot; Core never logs in to it.
 */
class PodHostService
{
    public function __construct(
        private readonly PodEnrolmentService $enrolment,
        private readonly PodCloudInit $cloudInit,
        private readonly PodJobSigner $signer,
        private readonly PodAgentUpgradeService $upgrades,
    ) {}

    public function providerFor(string $provider): ServerProvider
    {
        return match ($provider) {
            'hetzner' => app(HetznerCloudProvider::class),
            'digitalocean' => app(DigitalOceanProvider::class),
            'ovhcloud' => app(OvhCloudProvider::class),
            default => throw new ServerProviderException("Lifna cannot create servers at provider {$provider}; install the agent by hand instead."),
        };
    }

    /** @param array{server_type?: string, location?: string, backups?: bool} $options */
    public function create(string $provider, string $name, string $pool = 'shared', ?int $agencyId = null, array $options = []): Server
    {
        $this->coreUrl();
        $this->assertCanSignJobs();
        $this->providerFor($provider);
        $server = $this->enrolment->register($name, $pool, $agencyId, $provider);

        try {
            $this->launch($server, $options);
        } catch (\Throwable $e) {
            // Nothing exists at the provider, so leave no half-registered server behind.
            $server->delete();
            throw $e;
        }

        return $server;
    }

    /**
     * Records a customer's order for a dedicated server. Nothing is created at the provider until
     * an operator approves it, so an order alone never costs Lifna anything.
     */
    /** @param array{minor: int, currency: string}|null $providerCost */
    public function order(string $provider, string $name, string $serverType, string $location, int $monthlyPricePence, ?int $userId, ?int $agencyId = null, ?array $providerCost = null, ?int $workspaceId = null): Server
    {
        $this->providerFor($provider);
        $server = $this->enrolment->register($name, 'shared', $agencyId, $provider, $agencyId === null ? $userId : null, $workspaceId);
        $server->update([
            'provider_server_type' => $serverType,
            'provider_location' => $location,
            'ordered_at' => now(),
            'monthly_price_pence' => $monthlyPricePence,
            'monthly_cost_minor' => $providerCost['minor'] ?? null,
            'cost_currency' => $providerCost['currency'] ?? 'EUR',
        ]);
        Log::info('Dedicated server ordered', ['server' => $server->slug, 'provider' => $provider, 'type' => $serverType, 'location' => $location]);

        return $server;
    }

    public function approve(Server $server): Server
    {
        if (! $server->isAwaitingApproval()) {
            throw new ServerProviderException("{$server->name} is not waiting for approval.");
        }
        $this->coreUrl();
        $this->launch($server, array_filter([
            'server_type' => $server->provider_server_type,
            'location' => $server->provider_location,
        ]));

        return $server;
    }

    /**
     * A fresh one-time command that installs the agent and enrols it again: for a server whose
     * first-boot install failed, or one that pinned the wrong job key (or none) when it enrolled.
     * Issuing it voids any earlier unused token.
     */
    public function joinCommand(Server $server): string
    {
        if ($server->isRevoked() || $server->isLocal() || $server->isAwaitingApproval()) {
            throw new ServerProviderException("{$server->name} cannot be enrolled.");
        }
        $coreUrl = $this->coreUrl();
        $this->assertCanSignJobs();
        $version = $this->agentVersion();
        $this->assertAgentReleased($version);

        // A running agent only reads its enrolment at start, so restart it to pick up the new one.
        return $this->cloudInit->installCommand($coreUrl, $this->enrolment->issueToken($server), $version) . ' && sudo systemctl restart lifna-pod';
    }

    /** @param array{server_type?: string, location?: string, backups?: bool} $options */
    private function launch(Server $server, array $options): void
    {
        $this->assertCanSignJobs();
        $this->assertAgentReleased($this->agentVersion());
        $token = $this->enrolment->issueToken($server);
        $options['backups'] ??= (bool) config('lifna.dedicated.provider_backups');
        $created = $this->providerFor($server->provider)
            ->createServer($server, $this->cloudInit->render($this->coreUrl(), $token, $this->agentVersion()), $options);

        $server->update([
            'provider_server_id' => $created->providerServerId,
            'provider_location' => $created->location,
            'provider_server_type' => $created->serverType,
            'public_ipv4' => $created->ipv4,
            'public_ipv6' => $created->ipv6,
        ]);
        if ($server->provider === 'ovhcloud') {
            FinishOvhServerJob::dispatch($server, $options['backups'])->delay(now()->addMinute());
        }
        Log::info('Pod host created', ['server' => $server->slug, 'provider' => $server->provider, 'provider_id' => $created->providerServerId]);
    }

    /**
     * Registers a server the customer or operator runs themselves and returns the one-time
     * command that installs the agent and enrols it.
     *
     * @return array{server: Server, command: string}
     */
    public function connect(string $name, string $pool = 'shared', ?int $agencyId = null, ?int $userId = null, ?int $workspaceId = null): array
    {
        $coreUrl = $this->coreUrl();
        $this->assertCanSignJobs();
        $server = $this->enrolment->register($name, $pool, $agencyId, 'manual', $userId, $workspaceId);
        $token = $this->enrolment->issueToken($server);

        return ['server' => $server, 'command' => $this->cloudInit->installCommand($coreUrl, $token, $this->agentVersion())];
    }

    /** Some providers give a server its address only once it boots, so fill it in when it has one. */
    public function refreshAddresses(Server $server): void
    {
        if ($server->public_ipv4 !== null || $server->provider_server_id === null || $server->provider === 'manual' || $server->isLocal()) {
            return;
        }
        try {
            $provider = $this->providerFor($server->provider);
            if (! $provider instanceof AssignsAddressLater) {
                return;
            }
            $addresses = $provider->addresses($server);
        } catch (ServerProviderException) {
            return;
        }
        if ($addresses['ipv4'] !== null) {
            $server->update(['public_ipv4' => $addresses['ipv4'], 'public_ipv6' => $addresses['ipv6']]);
        }
    }

    public function destroy(Server $server): void
    {
        if ($server->isLocal()) {
            throw new ServerProviderException('The control-plane host cannot be destroyed.');
        }
        // A site being deleted doesn't count. If it did, a server that is gone for good would hold up the
        // deletion, and the site would stop the server being removed.
        if ($server->environments()->whereDoesntHave('site', fn ($site) => $site->where('status', 'deleting'))->exists()) {
            throw new ServerProviderException("{$server->slug} still hosts environments; move or delete them first.");
        }

        if (! $server->isRevoked()) {
            $this->enrolment->revoke($server);
        }
        if ($server->provider !== 'manual') {
            $this->providerFor($server->provider)->destroyServer($server);
        }
        Site::query()->where('staging_server_id', $server->id)->update(['staging_server_id' => null]);
        Log::warning('Pod host destroyed', ['server' => $server->slug, 'provider' => $server->provider]);
    }

    /**
     * Everything that would stop Lifna creating a Pod right now, so the admin pages can list it all
     * up front instead of failing on one setting at a time after a submit.
     *
     * @return list<string>
     */
    public function setupProblems(): array
    {
        $problems = [];
        foreach ([
            $this->coreUrl(...),
            $this->assertCanSignJobs(...),
            fn () => $this->assertAgentReleased($this->agentVersion()),
        ] as $check) {
            try {
                $check();
            } catch (ServerProviderException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return $problems;
    }

    private function coreUrl(): string
    {
        $configured = config('lifna.pod.core_url');
        $url = rtrim(is_string($configured) ? $configured : '', '/');
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (! is_string($host) || $host === '' || $scheme !== 'https') {
            throw new ServerProviderException('LIFNA_POD_CORE_URL (or APP_URL) must be an https URL that new Pods can reach.');
        }

        return $url;
    }

    /**
     * A server whose installer can't download the agent boots fine but never checks in, and its join code
     * expires, so refuse before creating it rather than leave the operator guessing.
     */
    /** A Pod pins Core's job key when it enrols; without one it only ever sends heartbeats. */
    private function assertCanSignJobs(): void
    {
        if (! $this->signer->configured()) {
            throw new ServerProviderException('Set LIFNA_POD_JOB_SIGNING_KEY before adding a Pod (generate it with `php artisan lifna:pod-job-key`). Without it the Pod can never run sites.');
        }
    }

    /** What the installer is told to fetch: the configured release, or the minimum when the pin is older than that. */
    private function agentVersion(): string
    {
        $configured = config()->string('lifna.pod.agent_version');

        return $configured === 'latest' ? $configured : ($this->upgrades->targetVersion() ?? $configured);
    }

    private function assertAgentReleased(string $version): void
    {
        // The version lands in a shell command and a URL on the new server, so anything but a plain tag is refused.
        if (preg_match('/\A(latest|v\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?)\z/', $version) !== 1) {
            throw new ServerProviderException('LIFNA_POD_AGENT_VERSION must be a release tag like v0.2.0, or latest; it is "' . addcslashes($version, "\0..\37\177..\377") . '".');
        }
        $releases = rtrim(config()->string('lifna.pod.agent_release_url'), '/');
        if ($releases === '') {
            return;
        }
        $url = $version === 'latest' ? "{$releases}/latest/download/checksums.txt" : "{$releases}/download/" . rawurlencode($version) . '/checksums.txt';

        $found = Cache::remember('lifna.pod.agent_release.' . md5($url), now()->addMinutes(10), function () use ($url): bool {
            try {
                return Http::timeout(10)->head($url)->successful();
            } catch (\Throwable) {
                return false;
            }
        });
        if (! $found) {
            throw new ServerProviderException("Lifna Pod agent {$version} has no release to install. Set LIFNA_POD_AGENT_VERSION to a published release (or latest) and try again.");
        }
    }
}
