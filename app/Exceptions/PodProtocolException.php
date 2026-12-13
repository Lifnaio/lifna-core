<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A Pod request or enrolment was refused. The message is safe to return to the Pod.
 */
class PodProtocolException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 401)
    {
        parent::__construct($message);
    }
}
