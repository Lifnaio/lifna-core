<?php

declare(strict_types=1);

namespace App\Services\PilotApi;

use RuntimeException;

/** An error the Pilot API returns as {"error": code, "message": …}. */
class PilotApiException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    public function __construct(public readonly string $errorCode, string $message, public readonly int $status, public readonly array $details = [])
    {
        parent::__construct($message);
    }
}
