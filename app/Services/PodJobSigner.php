<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\PodProtocolException;

/**
 * Signs job envelopes so a Pod only runs work that Core's key approved. The key is separate from
 * the database, so rows written by an attacker with DB access alone still cannot become jobs.
 */
class PodJobSigner
{
    /** @return array{public: string, secret: string, key_id: string} */
    public static function generateKeyPair(): array
    {
        return ReleaseSigner::generateKeyPair();
    }

    public function sign(string $envelope): string
    {
        return base64_encode(sodium_crypto_sign_detached('lifna-job-v1' . "\n" . $envelope, $this->secretKey()));
    }

    public function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey($this->secretKey()));
    }

    public function keyId(): string
    {
        return ReleaseSigner::keyIdFor(sodium_crypto_sign_publickey_from_secretkey($this->secretKey()));
    }

    public function configured(): bool
    {
        $configured = config('lifna.pod.job_signing_key');
        $secret = is_string($configured) ? base64_decode($configured, true) : false;

        return $secret !== false && strlen($secret) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES;
    }

    /** @return non-empty-string */
    private function secretKey(): string
    {
        $configured = config('lifna.pod.job_signing_key');
        $secret = is_string($configured) ? base64_decode($configured, true) : false;
        if ($secret === false || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new PodProtocolException('LIFNA_POD_JOB_SIGNING_KEY is missing or invalid; run `artisan lifna:pod-job-key`.', 503);
        }

        return $secret;
    }
}
