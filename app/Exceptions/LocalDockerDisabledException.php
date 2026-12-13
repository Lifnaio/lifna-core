<?php

declare(strict_types=1);

namespace App\Exceptions;

class LocalDockerDisabledException extends ServerExecutionUnavailableException
{
    public function __construct()
    {
        parent::__construct('Local Docker is turned off on this Lifna instance (LIFNA_LOCAL_DOCKER=false), so it cannot run container operations.');
    }
}
