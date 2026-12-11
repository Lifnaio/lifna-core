<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ReleaseArtifactException;

/**
 * Ed25519 signatures over release manifests, using PHP's bundled libsodium.
 */
class ReleaseSigner
{
    /** @return array{public: string, secret: string, key_id: string} base64 keys */
    public static function generateKeyPair(): array
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);

        return [
            'public' => base64_encode($public),
            'secret' => base64_encode(sodium_crypto_sign_secretkey($pair)),
            'key_id' => self::keyIdFor($public),
        ];
    }

    public static function keyIdFor(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 16);
    }

    public function currentKeyId(): string
    {
        return self::keyIdFor(sodium_crypto_sign_publickey_from_secretkey($this->secretKey()));
    }

    public function sign(string $payload): string
    {
        return base64_encode(sodium_crypto_sign_detached($payload, $this->secretKey()));
    }

    public function verify(string $payload, string $signature, string $keyId): bool
    {
        $publicKey = $this->trustedPublicKeys()[$keyId] ?? null;
        $decoded = base64_decode(trim($signature), true);
        if ($publicKey === null || $decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($decoded, $payload, $publicKey);
    }

    /** @return array<string, non-empty-string> key id => raw public key */
    private function trustedPublicKeys(): array
    {
        $keys = [];
        $configured = config('lifna.releases.signing_key');
        if (is_string($configured) && $configured !== '') {
            $public = sodium_crypto_sign_publickey_from_secretkey($this->secretKey());
            $keys[self::keyIdFor($public)] = $public;
        }

        $previous = config('lifna.releases.previous_public_keys', '');
        foreach (array_filter(array_map(trim(...), explode(',', is_string($previous) ? $previous : ''))) as $entry) {
            [$id, $encoded] = array_pad(explode(':', $entry, 2), 2, '');
            $public = base64_decode($encoded, true);
            // The id must match the key so a config typo can't make an unrelated key trusted under another id.
            if ($public !== false && $public !== '' && strlen($public) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && self::keyIdFor($public) === $id) {
                $keys[$id] = $public;
            }
        }

        return $keys;
    }

    /** @return non-empty-string */
    private function secretKey(): string
    {
        $configured = config('lifna.releases.signing_key');
        $secret = is_string($configured) ? base64_decode($configured, true) : false;
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new ReleaseArtifactException('LIFNA_RELEASE_SIGNING_KEY is missing or invalid. Generate one with `artisan lifna:release-signing-key`.');
        }

        return $secret;
    }
}
