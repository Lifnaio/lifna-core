<?php

declare(strict_types=1);

namespace App\Services;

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

    /** @return array{url: string, headers?: array<string, string>} */
    private function presign(string $disk, string $command, string $path): array
    {
        $adapter = Storage::disk($disk);
        if (! $adapter instanceof AwsS3V3Adapter) {
            throw new RuntimeException("Backup disk {$disk} must be S3-compatible object storage for Pod backups.");
        }
        $client = $adapter->getClient();
        $bucket = $adapter->getConfig()['bucket'] ?? null;
        if (! is_string($bucket) || $bucket === '') {
            throw new RuntimeException("Backup disk {$disk} has no bucket configured.");
        }
        $request = $client->createPresignedRequest(
            $client->getCommand($command, ['Bucket' => $bucket, 'Key' => $adapter->path($path)]),
            now()->addMinutes(self::TTL_MINUTES),
        );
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
