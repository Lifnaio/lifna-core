<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Psr\Http\Message\StreamInterface;

/**
 * Reads an object from storage a few megabytes at a time. A plain readStream() only streams when
 * PHP may open URLs itself (allow_url_fopen); otherwise the storage client first copies the whole
 * object into a temporary file, which fills a queue worker's small disk on a large backup.
 */
class StoredObjectStream
{
    public const string SCHEME = 'lifna-stored-object';

    private const int RANGE_BYTES = 8 * 1024 * 1024;

    /** @var resource|null Set by PHP when the stream is opened with a context. */
    public $context;

    /** @var \Closure(int, int): string */
    private \Closure $fetch;

    private int $size = 0;

    private int $fetched = 0;

    private string $buffer = '';

    private int $position = 0;

    /** @return resource|null */
    public static function open(string $disk, string $path)
    {
        $storage = Storage::disk($disk);
        if (! $storage instanceof AwsS3V3Adapter) {
            return $storage->readStream($path);
        }
        $client = $storage->getClient();
        $bucket = config()->string("filesystems.disks.{$disk}.bucket");
        $key = $storage->path($path);

        return self::over($storage->size($path), static function (int $from, int $to) use ($client, $bucket, $key): string {
            $body = $client->getObject(['Bucket' => $bucket, 'Key' => $key, 'Range' => "bytes={$from}-{$to}"])->get('Body');

            return $body instanceof StreamInterface ? (string) $body : '';
        });
    }

    /**
     * @param  \Closure(int, int): string  $fetch  returns the bytes from the first offset to the second, inclusive
     * @return resource|null
     */
    public static function over(int $size, \Closure $fetch)
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $stream = fopen(self::SCHEME . '://object', 'rb', false, stream_context_create([self::SCHEME => ['size' => $size, 'fetch' => $fetch]]));

        return $stream === false ? null : $stream;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $given = is_resource($this->context) ? (stream_context_get_options($this->context)[self::SCHEME] ?? []) : [];
        if (! ($given['fetch'] ?? null) instanceof \Closure || ! is_int($given['size'] ?? null)) {
            return false;
        }
        $this->fetch = $given['fetch'];
        $this->size = $given['size'];

        return true;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->buffer === '' && $this->fetched < $this->size) {
            $to = min($this->fetched + self::RANGE_BYTES, $this->size) - 1;
            $part = ($this->fetch)($this->fetched, $to);
            // A short answer would otherwise pass for the end of a truncated archive.
            if (strlen($part) !== $to - $this->fetched + 1) {
                return false;
            }
            $this->fetched = $to + 1;
            $this->buffer = $part;
        }
        // Read by position: PHP asks for 8 KB at a time, and re-slicing the buffer each time copies it again.
        $chunk = substr($this->buffer, $this->position, $count);
        $this->position += strlen($chunk);
        if ($this->position >= strlen($this->buffer)) {
            $this->buffer = '';
            $this->position = 0;
        }

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->buffer === '' && $this->fetched >= $this->size;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => $this->size];
    }

    public function stream_close(): void
    {
        $this->buffer = '';
    }
}
