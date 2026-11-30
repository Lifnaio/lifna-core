<?php

namespace App\Services;

use RuntimeException;

class ExportTarStream
{
    private readonly \DeflateContext $gzip;

    public function __construct(private readonly EncryptedExportWriter $writer)
    {
        $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
        if ($gzip === false) {
            throw new RuntimeException('Unable to initialize export compression.');
        }
        $this->gzip = $gzip;
    }

    public function add(string $name, int $size, callable $writeContents, int $mode = 0644): void
    {
        if (strlen($name) > 100 || $size < 0 || $size > 077777777777) {
            throw new RuntimeException('Unsupported export archive entry.');
        }
        $header = str_pad($name, 100, "\0")
            . sprintf('%07o', $mode) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%011o', $size) . "\0"
            . sprintf('%011o', time()) . "\0"
            . '        ' . '0' . str_repeat("\0", 100)
            . "ustar\0" . '00' . str_repeat("\0", 32 + 32 + 8 + 8 + 155 + 12);
        $bytes = unpack('C*', $header);
        if ($bytes === false) {
            throw new RuntimeException('Unable to construct export archive.');
        }
        $checksum = array_sum($bytes);
        $header = substr_replace($header, sprintf('%06o', $checksum) . "\0 ", 148, 8);
        $this->write($header);
        $written = 0;
        $writeContents(function (string $chunk) use (&$written, $size): void {
            $written += strlen($chunk);
            if ($written > $size) {
                throw new RuntimeException('Export archive entry exceeded its size.');
            }
            $this->write($chunk);
        });
        if ($written !== $size) {
            throw new RuntimeException('Export archive entry is incomplete.');
        }
        $this->write(str_repeat("\0", (512 - $size % 512) % 512));
    }

    public function finish(): void
    {
        $this->write(str_repeat("\0", 1024));
        $tail = deflate_add($this->gzip, '', ZLIB_FINISH);
        if ($tail === false) {
            throw new RuntimeException('Unable to finish export compression.');
        }
        $this->writer->push($tail);
        $this->writer->finish();
    }

    private function write(string $data): void
    {
        if ($data === '') {
            return;
        }
        $compressed = deflate_add($this->gzip, $data, ZLIB_NO_FLUSH);
        if ($compressed === false) {
            throw new RuntimeException('Unable to compress export.');
        }
        $this->writer->push($compressed);
    }
}
