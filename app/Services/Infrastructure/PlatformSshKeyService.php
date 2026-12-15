<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\PlatformSshKey;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Lifna's own Ed25519 SSH key, generated on first use and added to each provider through its API,
 * so nobody has to create one by hand and every server Lifna creates can be reached in an emergency.
 */
class PlatformSshKeyService
{
    public const NAME = 'lifna-cloud';

    public function current(): PlatformSshKey
    {
        return DB::transaction(fn (): PlatformSshKey => PlatformSshKey::lockForUpdate()->latest('id')->first() ?? $this->generate());
    }

    public function generate(): PlatformSshKey
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $secret = sodium_crypto_sign_secretkey($pair);
        $blob = $this->string('ssh-ed25519') . $this->string($public);

        return PlatformSshKey::create([
            'name' => self::NAME,
            'public_key' => 'ssh-ed25519 ' . base64_encode($blob) . ' ' . self::NAME,
            'private_key' => Crypt::encryptString($this->openSshPrivateKey($blob, $public, $secret)),
            'fingerprint_md5' => implode(':', str_split(md5($blob), 2)),
            'fingerprint_sha256' => 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '='),
        ]);
    }

    /** The unencrypted "openssh-key-v1" format that ssh and ssh-keygen read. */
    private function openSshPrivateKey(string $publicBlob, string $public, string $secret): string
    {
        $check = random_bytes(4);
        $private = $check . $check . $this->string('ssh-ed25519') . $this->string($public) . $this->string($secret) . $this->string(self::NAME);
        for ($pad = 1; strlen($private) % 8 !== 0; $pad++) {
            $private .= chr($pad);
        }

        $body = "openssh-key-v1\0" . $this->string('none') . $this->string('none') . $this->string('')
            . pack('N', 1) . $this->string($publicBlob) . $this->string($private);

        return "-----BEGIN OPENSSH PRIVATE KEY-----\n" . chunk_split(base64_encode($body), 70, "\n") . "-----END OPENSSH PRIVATE KEY-----\n";
    }

    private function string(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }
}
