<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * @phpstan-type DeviceRequest array{user_code: string, client_name: string, user_id: int|null, denied: bool}
 *
 * OAuth-style device authorisation for the `lifna` CLI: the CLI gets a device
 * code to poll with and a short user code the person approves in the browser.
 * The access token is only minted when the CLI collects it, so a plaintext
 * token never sits in the cache.
 */
class CliDeviceAuthService
{
    public const TTL_SECONDS = 600;

    public const POLL_INTERVAL_SECONDS = 3;

    public function __construct(private readonly LocalAccessTokenService $tokens) {}

    /**
     * @return array{device_code: string, user_code: string, expires_in: int, interval: int}
     */
    public function begin(string $clientName): array
    {
        $deviceCode = Str::random(48);
        // No vowels or look-alike characters: readable aloud, no accidental words.
        $userCode = $this->randomCode(4) . '-' . $this->randomCode(4);

        Cache::put($this->deviceKey($deviceCode), [
            'user_code' => $userCode,
            'client_name' => $clientName,
            'user_id' => null,
            'denied' => false,
        ], self::TTL_SECONDS);
        Cache::put($this->userCodeKey($userCode), $deviceCode, self::TTL_SECONDS);

        return [
            'device_code' => $deviceCode,
            'user_code' => $userCode,
            'expires_in' => self::TTL_SECONDS,
            'interval' => self::POLL_INTERVAL_SECONDS,
        ];
    }

    /**
     * @return array{user_code: string, client_name: string}|null
     */
    public function pending(string $userCode): ?array
    {
        $request = $this->requestForUserCode($userCode);
        if ($request === null || $request['user_id'] !== null || $request['denied']) {
            return null;
        }

        return ['user_code' => $request['user_code'], 'client_name' => $request['client_name']];
    }

    public function approve(string $userCode, User $user): bool
    {
        return $this->resolve($userCode, ['user_id' => $user->id]);
    }

    public function deny(string $userCode): bool
    {
        return $this->resolve($userCode, ['denied' => true]);
    }

    /**
     * @return array{status: 'pending'|'denied'|'expired'}|array{status: 'approved', token: string, expires_at: string|null}
     */
    public function collect(string $deviceCode): array
    {
        $key = $this->deviceKey($deviceCode);
        $request = $this->read($deviceCode);

        if ($request === null) {
            return ['status' => 'expired'];
        }
        if ($request['denied']) {
            $this->forget($deviceCode, $request['user_code']);

            return ['status' => 'denied'];
        }
        if ($request['user_id'] === null) {
            return ['status' => 'pending'];
        }

        // Pull before minting so two racing polls can't both collect a token.
        if (Cache::pull($key) === null) {
            return ['status' => 'expired'];
        }
        Cache::forget($this->userCodeKey($request['user_code']));

        $user = User::find($request['user_id']);
        if (! $user instanceof User) {
            return ['status' => 'expired'];
        }

        [$token, $plain] = $this->tokens->issue(
            $user,
            null,
            null,
            'Lifna CLI on ' . $request['client_name'],
            LocalAccessTokenService::CLI_ABILITIES,
            now()->addDays(max(1, config()->integer('lifna.cli.token_ttl_days', 90))),
        );

        return [
            'status' => 'approved',
            'token' => $plain,
            'expires_at' => $token->expires_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{user_id?: int, denied?: bool}  $changes
     */
    private function resolve(string $userCode, array $changes): bool
    {
        $deviceCode = Cache::get($this->userCodeKey($this->normalise($userCode)));
        if (! is_string($deviceCode)) {
            return false;
        }

        $request = $this->read($deviceCode);
        if ($request === null || $request['user_id'] !== null || $request['denied']) {
            return false;
        }

        Cache::put($this->deviceKey($deviceCode), array_merge($request, $changes), self::TTL_SECONDS);

        return true;
    }

    /**
     * @return DeviceRequest|null
     */
    private function requestForUserCode(string $userCode): ?array
    {
        $deviceCode = Cache::get($this->userCodeKey($this->normalise($userCode)));

        return is_string($deviceCode) ? $this->read($deviceCode) : null;
    }

    /**
     * @return DeviceRequest|null
     */
    private function read(string $deviceCode): ?array
    {
        $request = Cache::get($this->deviceKey($deviceCode));
        if (! is_array($request) || ! is_string($request['user_code'] ?? null) || ! is_string($request['client_name'] ?? null)) {
            return null;
        }

        return [
            'user_code' => $request['user_code'],
            'client_name' => $request['client_name'],
            'user_id' => is_int($request['user_id'] ?? null) ? $request['user_id'] : null,
            'denied' => ($request['denied'] ?? false) === true,
        ];
    }

    private function forget(string $deviceCode, string $userCode): void
    {
        Cache::forget($this->deviceKey($deviceCode));
        Cache::forget($this->userCodeKey($userCode));
    }

    private function normalise(string $userCode): string
    {
        $clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $userCode));

        return strlen($clean) === 8 ? substr($clean, 0, 4) . '-' . substr($clean, 4) : $clean;
    }

    private function randomCode(int $length): string
    {
        $alphabet = 'BCDFGHJKLMNPQRSTVWXZ';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $out;
    }

    private function deviceKey(string $deviceCode): string
    {
        return 'cli-device:' . hash('sha256', $deviceCode);
    }

    private function userCodeKey(string $userCode): string
    {
        return 'cli-user-code:' . $userCode;
    }
}
