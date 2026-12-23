<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Names the object storage that off-server backup copies go to, read from the configured disk's endpoint,
 * so the backups page can say where copies live without claiming a provider that isn't configured.
 */
class BackupStorageProvider
{
    /** @return array{brand: string, label: string}|null */
    public function describe(): ?array
    {
        $disk = config('lifna.backup_offsite.disk');
        if (! is_string($disk) || $disk === '') {
            return null;
        }

        $config = config("filesystems.disks.{$disk}");
        if (! is_array($config) || ($config['driver'] ?? null) !== 's3') {
            return null;
        }

        $endpoint = is_string($config['endpoint'] ?? null) ? strtolower($config['endpoint']) : '';

        return match (true) {
            str_contains($endpoint, 'your-objectstorage.com') => ['brand' => 'hetzner', 'label' => 'Hetzner Object Storage'],
            str_contains($endpoint, 'digitaloceanspaces.com') => ['brand' => 'digitalocean', 'label' => 'DigitalOcean Spaces'],
            str_contains($endpoint, 'r2.cloudflarestorage.com') => ['brand' => 'cloudflare', 'label' => 'Cloudflare R2'],
            $endpoint === '' || str_contains($endpoint, 'amazonaws.com') => ['brand' => 'aws', 'label' => 'Amazon S3'],
            default => null,
        };
    }
}
