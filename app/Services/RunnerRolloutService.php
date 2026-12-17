<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Bookkeeping for moving tenant environments onto a newly published runner: an admin's request
 * to roll out now, the lock that keeps two rollouts from restarting sites at once, and the
 * outcome of the last run for the Servers page.
 */
class RunnerRolloutService
{
    private const string REQUEST_KEY = 'lifna.runner_rollout.requested';

    private const string LAST_KEY = 'lifna.runner_rollout.last';

    private const string LOCK_KEY = 'lifna.runner_rollout.lock';

    public function __construct(private readonly RunnerImageResolver $images) {}

    public function request(User $user): void
    {
        // Without this a rollout started minutes after a publish could pin the build it replaces.
        $this->images->forgetConfiguredDigests();
        Cache::put(self::REQUEST_KEY, ['user' => $user->name, 'at' => now()->toIso8601String()], now()->addDay());
    }

    public function isRequested(): bool
    {
        return Cache::has(self::REQUEST_KEY);
    }

    /** @return array{user: string, at: Carbon}|null */
    public function pendingRequest(): ?array
    {
        $request = Cache::get(self::REQUEST_KEY);
        if (! is_array($request) || ! is_string($request['user'] ?? null) || ! is_string($request['at'] ?? null)) {
            return null;
        }

        return ['user' => $request['user'], 'at' => Carbon::parse($request['at'])];
    }

    public function takeRequest(): void
    {
        Cache::forget(self::REQUEST_KEY);
    }

    public function lock(): Lock
    {
        // Longer than any rollout should take; a crashed run frees it on its own.
        return Cache::lock(self::LOCK_KEY, 4 * 3600);
    }

    public function isRunning(): bool
    {
        $lock = $this->lock();
        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public function recordResult(bool $ok, string $summary, string $details): void
    {
        Cache::forever(self::LAST_KEY, ['ok' => $ok, 'summary' => $summary, 'details' => $details, 'at' => now()->toIso8601String()]);
    }

    /** @return array{ok: bool, summary: string, details: string, at: Carbon}|null */
    public function lastResult(): ?array
    {
        $last = Cache::get(self::LAST_KEY);
        if (! is_array($last) || ! is_string($last['summary'] ?? null) || ! is_string($last['details'] ?? null) || ! is_string($last['at'] ?? null)) {
            return null;
        }

        return ['ok' => ($last['ok'] ?? false) === true, 'summary' => $last['summary'], 'details' => $last['details'], 'at' => Carbon::parse($last['at'])];
    }
}
