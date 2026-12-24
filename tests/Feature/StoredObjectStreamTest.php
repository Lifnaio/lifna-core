<?php

declare(strict_types=1);

use App\Services\StoredObjectStream;
use Illuminate\Support\Facades\Storage;

test('an object is read in ranges of a few megabytes and comes out whole', function (): void {
    $object = random_bytes(20 * 1024 * 1024 + 123);
    $ranges = [];
    $stream = StoredObjectStream::over(strlen($object), function (int $from, int $to) use ($object, &$ranges): string {
        $ranges[] = $to - $from + 1;

        return substr($object, $from, $to - $from + 1);
    });

    $read = '';
    while (! feof($stream)) {
        $read .= fread($stream, 1024 * 1024);
    }
    fclose($stream);

    expect(hash('sha256', $read))->toBe(hash('sha256', $object))
        ->and(max($ranges))->toBeLessThanOrEqual(8 * 1024 * 1024)
        ->and(array_sum($ranges))->toBe(strlen($object));
});

test('a range that comes back short is a read error, not the end of the object', function (): void {
    $stream = StoredObjectStream::over(1000, fn (int $from, int $to): string => str_repeat('a', 10));

    expect(@fread($stream, 100))->toBeFalse()
        ->and(feof($stream))->toBeFalse();
    fclose($stream);
});

test('an empty object is at its end straight away', function (): void {
    $stream = StoredObjectStream::over(0, fn (): string => throw new RuntimeException('nothing to fetch'));

    expect(fread($stream, 100))->toBe('')
        ->and(feof($stream))->toBeTrue();
    fclose($stream);
});

test('a disk that is not object storage is read as before', function (): void {
    Storage::fake('s3');
    Storage::disk('s3')->put('a/b.txt', 'hello');

    $stream = StoredObjectStream::open('s3', 'a/b.txt');

    expect(stream_get_contents($stream))->toBe('hello');
});
