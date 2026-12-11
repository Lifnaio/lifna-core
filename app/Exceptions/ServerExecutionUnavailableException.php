<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * An environment's server cannot run operations: it is revoked, or it is a Pod server
 * and remote execution is not built yet. Callers must stop rather than fall back to local Docker.
 */
class ServerExecutionUnavailableException extends RuntimeException {}
