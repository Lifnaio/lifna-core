<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Mints + verifies short-lived signed tokens that authorise a single browser shell
 * session against the Node broker. Format is JWT-ish without the JWT lib dep:
 *
 *   <base64url(payload_json)>.<base64url(hmac_sha256(payload, secret))>
 *
 * Payload is single-env, single-user, single-jti, ~5 min TTL. The broker enforces
 * one-time use by tracking jtis until they expire — replays from a captured token
 * fail closed.
 */
class ShellTokenService
{
    /**
     * @param  list<string>|null  $command  Run this argv instead of an interactive login shell.
     * @return array{token: string, jti: string, expires_at: Carbon}
     */
    public function mint(User $user, Environment $env, string $container, ?int $ttl = null, ?array $command = null, bool $tty = true): array
    {
        $jti = (string) Str::uuid();
        $exp = now()->addSeconds($ttl ?? config('lifna.shell.session_ttl_seconds', 300))->timestamp;

        $payload = [
            'iss' => 'lifna',
            'sub' => $user->id,
            'env' => $env->id,
            'container' => $container,
            'jti' => $jti,
            'iat' => now()->timestamp,
            'exp' => $exp,
        ];

        // Only non-default sessions carry these claims, so tokens for the browser
        // shell stay byte-for-byte what older brokers expect.
        if ($command !== null) {
            $payload['cmd'] = array_values(array_map(strval(...), $command));
        }
        if (! $tty) {
            $payload['tty'] = false;
        }

        $body = $this->base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $sig = $this->base64UrlEncode(hash_hmac('sha256', $body, $this->secret(), true));

        return [
            'token' => $body . '.' . $sig,
            'jti' => $jti,
            'expires_at' => now()->setTimestamp($exp),
        ];
    }

    /**
     * Constant-time verification. Returns the payload array on success, null on
     * any signature/format/expiry failure (do not leak which check failed).
     */
    public function isConfigured(): bool
    {
        return filled(config('lifna.shell.token_secret')) && filled(config('lifna.shell.webhook_secret'));
    }

    public function verify(string $token): ?array
    {
        if (substr_count($token, '.') !== 1) {
            return null;
        }
        [$body, $sig] = explode('.', $token, 2);

        $expected = $this->base64UrlEncode(hash_hmac('sha256', $body, $this->secret(), true));
        if (! hash_equals($expected, $sig)) {
            return null;
        }

        $payload = json_decode($this->base64UrlDecode($body), true);
        if (! is_array($payload) || ! isset($payload['exp'], $payload['jti'])) {
            return null;
        }
        if ($payload['exp'] < now()->timestamp) {
            return null;
        }

        return $payload;
    }

    private function secret(): string
    {
        $secret = config('lifna.shell.token_secret');
        if (! $secret) {
            throw new \RuntimeException('LIFNA_SHELL_TOKEN_SECRET is not configured.');
        }

        return $secret;
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $token): string
    {
        return base64_decode(strtr($token, '-_', '+/'));
    }
}
