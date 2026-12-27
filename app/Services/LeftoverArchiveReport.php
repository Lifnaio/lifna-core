<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Backup;
use App\Models\DataExportRequest;
use App\Models\DataTransfer;
use App\Models\Release;
use App\Models\Site;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;

/** Finds files in storage that no database row points to any more. It only reads. */
class LeftoverArchiveReport
{
    /** @return list<array{type: string, site: string, site_exists: bool|null, disk: string, path: string, bytes: int, modified: int}> */
    public function files(): array
    {
        $found = [];
        $disk = config('lifna.backup_offsite.disk');
        if (is_string($disk) && $disk !== '') {
            $prefix = trim(config()->string('lifna.backup_offsite.prefix', 'lifna-backups'), '/');
            // Listed before the database is read: a row always exists before its file does.
            $backups = $this->matching($disk, $prefix, '#^(?<site>[^/]+)/[^/]+/(?<key>\d+)/[^/]+/[^/]+$#');
            $exports = $this->matching($disk, 'lifna-exports', '#^(?<site>\d+)/[^/]+$#');
            $transfers = $this->matching($disk, 'lifna-transfers', '#^(?<key>[^/]+)/[^/]+$#');

            $found = [
                ...$this->leftoverBackups($disk, $backups),
                ...$this->leftoverExports($disk, $exports),
                ...$this->leftoverTransfers($disk, $transfers),
            ];
        }

        $releaseDisk = config()->string('lifna.releases.disk', 'releases');
        $releases = $this->matching($releaseDisk, trim(config()->string('lifna.releases.prefix', 'releases'), '/'), '#^(?<site>\d+)/(?<key>[^/.]+)\.[^/]+$#');
        $kept = $this->lookup(Release::where('status', '!=', 'expired')->pluck('uid')->all());
        $siteIds = $this->lookup(Site::withTrashed()->pluck('id')->all());
        foreach ($releases as $file) {
            // Generated ids are stored in lower case; compare without relying on it.
            if (! isset($kept[strtolower($file['key'])])) {
                $found[] = $this->entry('release', "site #{$file['site']}", isset($siteIds[$file['site']]), $releaseDisk, $file);
            }
        }

        return $found;
    }

    /**
     * @param  list<array{path: string, bytes: int, modified: int, site: string, key: string}>  $files
     * @return list<array{type: string, site: string, site_exists: bool|null, disk: string, path: string, bytes: int, modified: int}>
     */
    private function leftoverBackups(string $disk, array $files): array
    {
        $recorded = [];
        $inProgress = [];
        Backup::withTrashed()->whereNull('deleted_at_storage')->select(['id', 'status', 'offsite_paths'])
            ->chunkById(500, function ($backups) use (&$recorded, &$inProgress): void {
                foreach ($backups as $backup) {
                    if (in_array($backup->status, ['pending', 'running'], true)) {
                        $inProgress[$backup->id] = true;
                    }
                    foreach ($backup->offsite_paths ?? [] as $path) {
                        $recorded[$path] = true;
                    }
                }
            });
        $slugs = $this->lookup(Site::withTrashed()->pluck('slug')->all());

        $found = [];
        foreach ($files as $file) {
            if (! isset($recorded[$file['path']]) && ! isset($inProgress[$file['key']])) {
                $found[] = $this->entry('backup', $file['site'], isset($slugs[strtolower($file['site'])]), $disk, $file);
            }
        }

        return $found;
    }

    /**
     * @param  list<array{path: string, bytes: int, modified: int, site: string, key: string}>  $files
     * @return list<array{type: string, site: string, site_exists: bool|null, disk: string, path: string, bytes: int, modified: int}>
     */
    private function leftoverExports(string $disk, array $files): array
    {
        $recorded = $this->lookup(DataExportRequest::where('status', '!=', 'expired')->whereNotNull('file_path')->pluck('file_path')->all());
        $siteIds = $this->lookup(Site::withTrashed()->pluck('id')->all());

        $found = [];
        foreach ($files as $file) {
            if (! isset($recorded[strtolower($file['path'])])) {
                $found[] = $this->entry('export', "site #{$file['site']}", isset($siteIds[$file['site']]), $disk, $file);
            }
        }

        return $found;
    }

    /**
     * @param  list<array{path: string, bytes: int, modified: int, site: string, key: string}>  $files
     * @return list<array{type: string, site: string, site_exists: bool|null, disk: string, path: string, bytes: int, modified: int}>
     */
    private function leftoverTransfers(string $disk, array $files): array
    {
        $kept = $this->lookup(DataTransfer::whereNull('archives_deleted_at')->pluck('ulid')->all());

        $found = [];
        foreach ($files as $file) {
            if (! isset($kept[strtolower($file['key'])])) {
                // The path only holds the transfer's own id, so which site it was for went with the row.
                $found[] = $this->entry('DDEV copy', 'unknown', null, $disk, $file);
            }
        }

        return $found;
    }

    /** @return list<array{path: string, bytes: int, modified: int, site: string, key: string}> */
    private function matching(string $disk, string $directory, string $pattern): array
    {
        $files = [];
        foreach (Storage::disk($disk)->listContents($directory, true) as $item) {
            if (! $item instanceof FileAttributes) {
                continue;
            }
            if (preg_match($pattern, substr((string) $item->path(), strlen($directory) + 1), $match) !== 1) {
                continue;
            }
            $files[] = [
                'path' => $item->path(),
                'bytes' => (int) $item->fileSize(),
                'modified' => (int) $item->lastModified(),
                'site' => $match['site'] ?? '',
                'key' => $match['key'] ?? '',
            ];
        }

        return $files;
    }

    /**
     * @param  array{path: string, bytes: int, modified: int, site: string, key: string}  $file
     * @return array{type: string, site: string, site_exists: bool|null, disk: string, path: string, bytes: int, modified: int}
     */
    private function entry(string $type, string $site, ?bool $siteExists, string $disk, array $file): array
    {
        return ['type' => $type, 'site' => $site, 'site_exists' => $siteExists, 'disk' => $disk, 'path' => $file['path'], 'bytes' => $file['bytes'], 'modified' => $file['modified']];
    }

    /**
     * @param  array<mixed>  $values
     * @return array<array-key, true>
     */
    private function lookup(array $values): array
    {
        return array_fill_keys(array_map(static fn (mixed $value): string => strtolower(is_scalar($value) ? (string) $value : ''), $values), true);
    }
}
