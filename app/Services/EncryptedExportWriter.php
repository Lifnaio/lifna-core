<?php

namespace App\Services;

use RuntimeException;

class EncryptedExportWriter
{
    private const int CHUNK_SIZE = 65536;

    private string $state;

    private bool $finished = false;

    /** @param resource $output */
    public function __construct(private $output, string $key)
    {
        [$this->state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        $this->writeAll($header);
    }

    public function push(string $data): void
    {
        if ($this->finished) {
            throw new RuntimeException('Encrypted stream is already complete.');
        }

        while ($data !== '') {
            $chunk = substr($data, 0, self::CHUNK_SIZE);
            $data = substr($data, strlen($chunk));
            $frame = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, $chunk);
            $this->writeAll(pack('N', strlen($frame)) . $frame);
        }
    }

    public function finish(): void
    {
        if ($this->finished) {
            throw new RuntimeException('Encrypted stream is already complete.');
        }
        $frame = sodium_crypto_secretstream_xchacha20poly1305_push($this->state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        $this->writeAll(pack('N', strlen($frame)) . $frame);
        $this->finished = true;
    }

    private function writeAll(string $data): void
    {
        while ($data !== '') {
            $written = fwrite($this->output, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not write export stream.');
            }
            $data = substr($data, $written);
        }
    }
}
