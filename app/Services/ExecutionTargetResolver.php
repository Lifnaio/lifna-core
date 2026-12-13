<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;
use Closure;

class ExecutionTargetResolver
{
    /** @param (Closure(): PodSiteProvisioningService)|null $pod */
    public function __construct(
        private readonly SiteProvisioningService $local,
        private readonly ?Closure $pod = null,
    ) {}

    public function serverFor(Environment $env): Server
    {
        return $env->server ?? Server::local();
    }

    public function for(Environment $env): SiteProvisioningService
    {
        $server = $this->serverFor($env);

        if ($server->isRevoked()) {
            throw new ServerExecutionUnavailableException("Server {$server->slug} is revoked and accepts no operations.");
        }

        if ($server->isLocal()) {
            return $this->local;
        }

        if (! config('lifna.pod.enabled')) {
            throw new ServerExecutionUnavailableException("Server {$server->slug} is a Pod server and the Pod protocol is turned off.");
        }

        // A degraded Pod has missed a few heartbeats but may still pick jobs up; an offline or
        // never-enrolled one would just leave the caller waiting for a timeout.
        if (! in_array($server->status, ['active', 'degraded'], true)) {
            throw new ServerExecutionUnavailableException("Pod {$server->slug} is {$server->status} and cannot run operations.");
        }

        return $this->pod instanceof Closure ? ($this->pod)() : app(PodSiteProvisioningService::class);
    }
}
