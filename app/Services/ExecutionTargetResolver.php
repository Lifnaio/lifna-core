<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Server;

class ExecutionTargetResolver
{
    public function __construct(private readonly SiteProvisioningService $local) {}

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

        if (! $server->isLocal()) {
            throw new ServerExecutionUnavailableException("Server {$server->slug} is a Pod server; remote execution is not available yet.");
        }

        return $this->local;
    }
}
