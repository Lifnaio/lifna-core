<?php

namespace App\Services;

use RuntimeException;

class BackupArchiveCryptor
{
    private const string MAGIC = "LIFNA-BK1\0";

    // Written by Pods: the 8-byte backup id follows, and the key is derived for that backup only.
    private const string POD_MAGIC = "LIFNA-BK2\0";

    private const string POD_KEY_CONTEXT = 'LifnaBk2';

    private const int HEADER_BYTES = 24;

    /** The key that seals one Pod backup. A Pod gets this, never the master key. */
    public function podArchiveKey(int $backupId): string
    {
        if ($backupId < 1) {
            throw new RuntimeException('A Pod archive key needs a backup id.');
        }

        return sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $backupId, self::POD_KEY_CONTEXT, $this->key());
    }

    public function encrypt(string $source): string
    {
        $target = $source . '.enc';
        $input = fopen($source, 'rb');
        $output = fopen($target, 'wb');
        if (! is_resource($input) || ! is_resource($output)) {
            throw new RuntimeException('Could not open backup archive for encryption.');
        }

        try {
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
            $this->write($output, self::MAGIC . $state[1]);
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read backup archive during encryption.');
                }
                $tag = feof($input) ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                $this->write($output, sodium_crypto_secretstream_xchacha20poly1305_push($state[0], $chunk, '', $tag));
            }
        } catch (\Throwable $e) {
            @unlink($target);
            throw $e;
        } finally {
            fclose($input);
            fclose($output);
        }

        if (! unlink($source)) {
            throw new RuntimeException('Encrypted backup was created but plaintext archive could not be removed.');
        }

        return $target;
    }

    public function decryptToTemporaryFile(string $source): string
    {
        $target = tempnam(sys_get_temp_dir(), 'lifna-restore-');
        if ($target === false) {
            throw new RuntimeException('Could not allocate an isolated restore file.');
        }
        $input = fopen($source, 'rb');
        $output = fopen($target, 'wb');
        if (! is_resource($input) || ! is_resource($output)) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            @unlink($target);
            throw new RuntimeException('Could not open encrypted backup archive.');
        }

        try {
            $magic = fread($input, strlen(self::MAGIC));
            $key = match ($magic) {
                self::MAGIC => $this->key(),
                self::POD_MAGIC => $this->podArchiveKey($this->readKeyId($input)),
                default => throw new RuntimeException('Encrypted backup format is not recognised.'),
            };
            $header = fread($input, self::HEADER_BYTES);
            if ($header === false || strlen($header) !== self::HEADER_BYTES) {
                throw new RuntimeException('Encrypted backup header is invalid.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
            $final = false;
            while (! feof($input)) {
                $chunk = fread($input, 1024 * 1024 + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read encrypted backup archive.');
                }
                if ($chunk === '') {
                    continue;
                }
                $pulled = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk);
                if ($pulled === false) {
                    throw new RuntimeException('Encrypted backup authentication failed.');
                }
                $this->write($output, (string) $pulled[0]);
                if ($pulled[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if (! feof($input)) {
                        throw new RuntimeException('Encrypted backup has trailing data.');
                    }
                    $final = true;
                }
            }
            if (! $final) {
                throw new RuntimeException('Encrypted backup is incomplete.');
            }
        } catch (\Throwable $e) {
            @unlink($target);
            throw $e;
        } finally {
            fclose($input);
            fclose($output);
        }

        return $target;
    }

    public function isEncryptedFile(string $source): bool
    {
        $handle = @fopen($source, 'rb');
        if (! is_resource($handle)) {
            return false;
        }
        try {
            return in_array(fread($handle, strlen(self::MAGIC)), [self::MAGIC, self::POD_MAGIC], true);
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $input */
    private function readKeyId($input): int
    {
        $raw = fread($input, 8);
        if ($raw === false || strlen($raw) !== 8) {
            throw new RuntimeException('Encrypted backup header is invalid.');
        }
        $id = unpack('P', $raw)[1] ?? 0;

        return is_int($id) ? $id : 0;
    }

    private function key(): string
    {
        if (! function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            throw new RuntimeException('The Sodium PHP extension is required for encrypted backups.');
        }
        $encoded = config('lifna.backup.encryption_key');
        $key = is_string($encoded) ? base64_decode($encoded, true) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('LIFNA_BACKUP_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        }

        return $key;
    }

    /** @param resource $handle */
    private function write($handle, string $data): void
    {
        $written = fwrite($handle, $data);
        if ($written !== strlen($data)) {
            throw new RuntimeException('Could not write encrypted backup archive.');
        }
    }
}
