<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Checks a backup archive's gzip stream end-to-end as it is read, so truncation and CRC errors are
 * caught without keeping a copy; gzopen() would silently pass through a file that isn't gzip at all.
 */
class BackupArchiveInspector
{
    // A dump can inflate to hundreds of times its size, so feed it slowly enough to stay within a worker's memory.
    private const int SLICE_BYTES = 65536;

    private const int TAR_HEADER_BYTES = 512;

    private readonly \InflateContext $context;

    private bool $valid = true;

    private string $head = '';

    public function __construct()
    {
        $context = inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            throw new \RuntimeException('Could not start checking the backup archive.');
        }
        $this->context = $context;
    }

    public function push(string $chunk): void
    {
        for ($offset = 0; $this->valid && $offset < strlen($chunk); $offset += self::SLICE_BYTES) {
            $inflated = @inflate_add($this->context, substr($chunk, $offset, self::SLICE_BYTES));
            if ($inflated === false) {
                $this->valid = false;

                return;
            }
            if (strlen($this->head) < self::TAR_HEADER_BYTES) {
                $this->head .= substr($inflated, 0, self::TAR_HEADER_BYTES - strlen($this->head));
            }
        }
    }

    public function isGzip(): bool
    {
        return $this->valid && inflate_get_status($this->context) === ZLIB_STREAM_END;
    }

    public function isGzippedTar(): bool
    {
        return $this->isGzip() && substr($this->head, 257, 5) === 'ustar';
    }
}
