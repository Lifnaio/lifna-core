<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;

/** What to write down, and what to say, when Stripe doesn't do what it was asked. */
class StripeFailure
{
    /** @param  array<string, mixed>  $context */
    public function log(ApiErrorException $e, array $context = []): void
    {
        $error = $e->getError();
        $secret = config('cashier.secret');

        Log::error('Stripe refused a workspace billing request', [
            'message' => $this->reason($e),
            'type' => $e::class,
            'code' => $e->getStripeCode(),
            'param' => $error !== null && is_string($error->param ?? null) ? $error->param : null,
            'status' => $e->getHttpStatus(),
            'request' => $e->getRequestId(),
            'keys' => is_string($secret) && preg_match('/^(sk|rk)_live_/', $secret) === 1 ? 'live' : 'test',
            ...$context,
        ]);
    }

    public function message(ApiErrorException $e, ?User $user): string
    {
        $message = $this->mayPass($e)
            ? 'Stripe could not do that just now, and nothing has changed. Please try again in a minute.'
            : 'Stripe refused that, and nothing has changed. Trying again won’t help, so please contact support.';

        return $user?->isAdmin() === true ? "{$message} Stripe said: {$this->reason($e)}" : $message;
    }

    private function mayPass(ApiErrorException $e): bool
    {
        if ($e instanceof ApiConnectionException) {
            return true;
        }
        if ($e instanceof RateLimitException) {
            return true;
        }
        if ($e->getHttpStatus() === 409) {
            return true;
        }

        return (int) $e->getHttpStatus() >= 500;
    }

    /** Stripe quotes back what it was sent, which can be a customer's email address. */
    private function reason(ApiErrorException $e): string
    {
        return (string) preg_replace('/[^\s@\'"<>]+@[^\s@\'"<>]+/', '[email]', $e->getMessage());
    }
}
