<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A transfer that can't go ahead for a reason the person can act on. The site holds the data it had before, unless the message says otherwise. */
class DataTransferRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409, ?\Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }
}
