<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * A Pilot failure that retrying cannot fix, such as failed repository CI.
 */
class PilotNeedsReviewException extends RuntimeException
{
    /** @param bool $awaitingRelease nothing the customer does helps until someone publishes a release */
    public function __construct(string $message, public readonly bool $awaitingRelease = false)
    {
        parent::__construct($message);
    }
}
