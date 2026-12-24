<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Something the workspace's plan doesn't allow. The message is written for the customer. */
class WorkspaceBillingException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $reason = 'plan')
    {
        parent::__construct($message);
    }

    // A refusal the customer can act on, not a fault to log.
    public function report(): bool
    {
        return false;
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        return $request->expectsJson()
            ? new JsonResponse(['message' => $this->getMessage(), 'reason' => $this->reason], 402)
            : back()->withInput()->withErrors(['plan' => $this->getMessage()])->with('error', $this->getMessage());
    }
}
