<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PodProtocolException;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Checks a Pod's Ed25519 request signature, its timestamp and a single-use nonce, so a captured
 * request cannot be replayed and no bearer secret ever travels with it.
 */
class PodRequestVerifier
{
    public static function canonical(string $method, string $uri, string $timestamp, string $nonce, string $body): string
    {
        return implode("\n", ['lifna-pod-v1', strtoupper($method), $uri, $timestamp, $nonce, hash('sha256', $body)]);
    }

    public function verify(Request $request): Server
    {
        $serverId = (string) $request->header('X-Lifna-Pod', '');
        $timestamp = (string) $request->header('X-Lifna-Timestamp', '');
        $nonce = (string) $request->header('X-Lifna-Nonce', '');
        $signature = base64_decode((string) $request->header('X-Lifna-Signature', ''), true);

        if (! ctype_digit($serverId) || ! ctype_digit($timestamp) || preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) !== 1 || $signature === false) {
            throw new PodProtocolException('Missing or malformed Pod signature headers.');
        }
        if (abs(now()->getTimestamp() - (int) $timestamp) > config()->integer('lifna.pod.clock_skew_seconds')) {
            throw new PodProtocolException('Request timestamp is outside the allowed clock skew.');
        }

        $server = Server::find((int) $serverId);
        if (! $server instanceof Server || $server->isLocal() || $server->isRevoked() || $server->pod_public_key === null) {
            throw new PodProtocolException('Unknown or revoked Pod.');
        }
        $publicKey = base64_decode($server->pod_public_key, true);
        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new PodProtocolException('Invalid Pod signature.');
        }

        $message = self::canonical($request->getMethod(), $request->getRequestUri(), $timestamp, $nonce, $request->getContent());
        if (! sodium_crypto_sign_verify_detached($signature, $message, $publicKey)) {
            throw new PodProtocolException('Invalid Pod signature.');
        }

        // Checked after the signature so an attacker cannot burn a Pod's nonces with unsigned requests.
        if (! Cache::add("pod-nonce:{$server->id}:{$nonce}", true, config()->integer('lifna.pod.nonce_ttl_seconds'))) {
            throw new PodProtocolException('Nonce already used.');
        }

        return $server;
    }
}
