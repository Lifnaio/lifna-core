<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Server;
use App\Services\PodEnrolmentService;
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
    ) {}

    public function providerFor(string $provider): ServerProvider
    {
        return match ($provider) {
            'hetzner' => app(HetznerCloudProvider::class),
            default => throw new ServerProviderException("Lifna cannot create servers at provider {$provider}; install the agent by hand instead."),
        };
    }

    /** @param array{server_type?: string, location?: string} $options */
    public function create(string $provider, string $name, string $pool = 'shared', ?int $agencyId = null, array $options = []): Server
    {
        $coreUrl = $this->coreUrl();
        $driver = $this->providerFor($provider);
        $server = $this->enrolment->register($name, $pool, $agencyId, $provider);
        $token = $this->enrolment->issueToken($server);

        try {
            $created = $driver->createServer($server, $this->cloudInit->render($coreUrl, $token, config()->string('lifna.pod.agent_version')), $options);
        } catch (\Throwable $e) {
            // Nothing exists at the provider, so leave no half-registered server behind.
            $server->delete();
            throw $e;
        }

        $server->update([
            'provider_server_id' => $created->providerServerId,
            'provider_location' => $created->location,
            'provider_server_type' => $created->serverType,
            'public_ipv4' => $created->ipv4,
            'public_ipv6' => $created->ipv6,
        ]);
        Log::info('Pod host created', ['server' => $server->slug, 'provider' => $provider, 'provider_id' => $created->providerServerId]);

        return $server;
    }

    /**
     * Registers a server the customer or operator runs themselves and returns the one-time
     * command that installs the agent and enrols it.
     *
     * @return array{server: Server, command: string}
     */
    public function connect(string $name, string $pool = 'shared', ?int $agencyId = null, ?int $userId = null): array
    {
        $coreUrl = $this->coreUrl();
        $server = $this->enrolment->register($name, $pool, $agencyId, 'manual');
        if ($userId !== null) {
            $server->update(['user_id' => $userId]);
        }
        $token = $this->enrolment->issueToken($server);

        return ['server' => $server, 'command' => $this->cloudInit->installCommand($coreUrl, $token, config()->string('lifna.pod.agent_version'))];
    }

    public function destroy(Server $server): void
    {
        if ($server->isLocal()) {
            throw new ServerProviderException('The control-plane host cannot be destroyed.');
        }
        if ($server->environments()->exists()) {
            throw new ServerProviderException("{$server->slug} still hosts environments; move or delete them first.");
        }

        if (! $server->isRevoked()) {
            $this->enrolment->revoke($server);
        }
        if ($server->provider !== 'manual') {
            $this->providerFor($server->provider)->destroyServer($server);
        }
        Log::warning('Pod host destroyed', ['server' => $server->slug, 'provider' => $server->provider]);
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
}
