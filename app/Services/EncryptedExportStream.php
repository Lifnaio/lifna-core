<?php

namespace App\Services;

use RuntimeException;

class EncryptedExportStream
{
    private const int CHUNK_SIZE = 65536;

    /**
     * @param  resource  $input
     * @param  resource  $output
     */
    public function encrypt($input, $output, string $key): void
    {
        $writer = new EncryptedExportWriter($output, $key);

        while (! feof($input)) {
            $chunk = fread($input, self::CHUNK_SIZE);
            if ($chunk === false) {
                throw new RuntimeException('Could not read export stream.');
            }
            if ($chunk !== '') {
                $writer->push($chunk);
            }
        }

        $writer->finish();
    }

    /**
     * @param  resource  $input
     * @param  resource  $output
     */
    public function decrypt($input, $output, string $key): void
    {
        $this->decryptEach($input, fn (string $chunk) => $this->write($output, $chunk), $key);
    }

    /** @param resource $input */
    public function decryptEach($input, callable $consumer, string $key): void
    {
        $header = $this->read($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        do {
            $frame = unpack('Nlength', $this->read($input, 4));
            if ($frame === false) {
                throw new RuntimeException('Invalid encrypted export frame.');
            }
            $length = $frame['length'];
            if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $length > self::CHUNK_SIZE + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                throw new RuntimeException('Invalid encrypted export frame.');
            }
            $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->read($input, $length));
            if ($result === false) {
                throw new RuntimeException('Export authentication failed.');
            }
            [$chunk, $tag] = $result;
            $consumer($chunk);
        } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

        if (fread($input, 1) !== '') {
            throw new RuntimeException('Unexpected data after export.');
        }
    }

    /**
     * @param  resource  $stream
     * @param  positive-int  $length
     */
    private function read($stream, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($stream, max(1, $length - strlen($data)));
            if ($part === false || $part === '') {
                throw new RuntimeException('Encrypted export is truncated.');
            }
            $data .= $part;
        }

        return $data;
    }

    /** @param resource $stream */
    private function write($stream, string $data): void
    {
        while ($data !== '') {
            $written = fwrite($stream, $data);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Could not write export stream.');
            }
            $data = substr($data, $written);
        }
    }
}
