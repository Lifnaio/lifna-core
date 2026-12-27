<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** A transfer that can't go ahead for a reason the person can act on. Nothing on the site has changed. */
class DataTransferRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
