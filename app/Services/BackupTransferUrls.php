<?php

declare(strict_types=1);

namespace App\Services;

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Short-lived presigned URLs on the offsite backup disk, so a Pod can move one archive
 * without ever holding the storage credentials.
 */
class BackupTransferUrls
{
    private const int TTL_MINUTES = 60;

    public function supports(string $disk): bool
    {
        return Storage::disk($disk) instanceof AwsS3V3Adapter;
    }

    /** @return array{url: string, headers?: array<string, string>} */
    public function upload(string $disk, string $path): array
    {
        return $this->presign($disk, 'PutObject', $path);
    }

    /** @return array{url: string, headers?: array<string, string>} */
    public function download(string $disk, string $path): array
    {
        return $this->presign($disk, 'GetObject', $path);
    }

    /** Starts an upload in parts and returns its id. A single upload can't carry more than 5 GB. */
    public function startParts(string $disk, string $path): string
    {
        [$client, $object] = $this->object($disk, $path);
        $id = $client->createMultipartUpload($object)['UploadId'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('Object storage did not start the upload.');
        }

        return $id;
    }

    /** @return array{url: string, headers?: array<string, string>} */
    public function uploadPart(string $disk, string $path, string $uploadId, int $number, int $ttlMinutes): array
    {
        return $this->presign($disk, 'UploadPart', $path, ['UploadId' => $uploadId, 'PartNumber' => $number], $ttlMinutes);
    }

    /** @return array<int, array{etag: string, bytes: int}> the parts that have arrived, by number */
    public function arrivedParts(string $disk, string $path, string $uploadId): array
    {
        [$client, $object] = $this->object($disk, $path);
        $parts = [];
        foreach ($client->getPaginator('ListParts', [...$object, 'UploadId' => $uploadId]) as $page) {
            /** @var list<array{PartNumber: int, ETag: string, Size: int}> $arrived */
            $arrived = $page['Parts'] ?? [];
            foreach ($arrived as $part) {
                $parts[(int) $part['PartNumber']] = ['etag' => $part['ETag'], 'bytes' => (int) $part['Size']];
            }
        }
        ksort($parts);

        return $parts;
    }

    /** @param  array<int, array{etag: string, bytes: int}>  $parts */
    public function finishParts(string $disk, string $path, string $uploadId, array $parts): void
    {
        [$client, $object] = $this->object($disk, $path);
        $client->completeMultipartUpload([...$object, 'UploadId' => $uploadId, 'MultipartUpload' => [
            'Parts' => array_map(fn (int $number): array => ['PartNumber' => $number, 'ETag' => $parts[$number]['etag']], array_keys($parts)),
        ]]);
    }

    public function abandonParts(string $disk, string $path, string $uploadId): void
    {
        [$client, $object] = $this->object($disk, $path);
        try {
            $client->abortMultipartUpload([...$object, 'UploadId' => $uploadId]);
        } catch (S3Exception $e) {
            if ($e->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $e;
            }
        }
    }

    /** @return array{0: S3Client, 1: array{Bucket: string, Key: string}} */
    private function object(string $disk, string $path): array
    {
        $adapter = Storage::disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new RuntimeException("Backup disk {$disk} must be S3-compatible object storage for Pod backups.");
        }
        $bucket = $adapter->getConfig()['bucket'] ?? null;
        if (! is_string($bucket) || $bucket === '') {
            throw new RuntimeException("Backup disk {$disk} has no bucket configured.");
        }

        return [$adapter->getClient(), ['Bucket' => $bucket, 'Key' => $adapter->path($path)]];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{url: string, headers?: array<string, string>}
     */
    private function presign(string $disk, string $command, string $path, array $params = [], int $ttlMinutes = self::TTL_MINUTES): array
    {
        [$client, $object] = $this->object($disk, $path);
        $request = $client->createPresignedRequest($client->getCommand($command, [...$object, ...$params]), now()->addMinutes($ttlMinutes));
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            if (strcasecmp((string) $name, 'host') !== 0) {
                $headers[(string) $name] = implode(', ', $values);
            }
        }

        $transfer = ['url' => (string) $request->getUri()];
        // An empty PHP array would reach the Pod as a JSON list, not an object, so leave it out.
        if ($headers !== []) {
            $transfer['headers'] = $headers;
        }

        return $transfer;
    }
}
