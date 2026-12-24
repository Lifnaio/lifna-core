<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;

/**
 * Logs what a queue worker's own disk holds around each job. A worker that goes over its disk
 * limit is replaced without a word, so these lines are the only record of what filled it.
 */
class WorkerDiskReport
{
    private const int NOTABLE_CHANGE_BYTES = 20 * 1024 * 1024;

    // Enough for the temporary and storage directories; a runaway tree must not stall the worker.
    private const int MAX_ENTRIES = 50000;

    /** @var array<string, int>|null */
    private ?array $before = null;

    public function __construct(private readonly ?string $tempDirectory = null) {}

    private bool $watching = false;

    /** Called from the worker's loop, so jobs run inline by a web request or a command are not measured. */
    public function watch(): void
    {
        $this->watching = true;
    }

    public function before(string $job): void
    {
        if (! $this->watching) {
            return;
        }
        $this->before = $this->measure();
        Log::info('Worker disk before job', ['job' => $job] + $this->megabytes($this->before));
    }

    public function after(string $job, string $outcome): void
    {
        $before = $this->before;
        $this->before = null;
        if ($before === null) {
            return;
        }
        $after = $this->measure();
        $grown = [];
        foreach ($after as $where => $bytes) {
            if ($where !== 'free' && abs($bytes - ($before[$where] ?? 0)) >= self::NOTABLE_CHANGE_BYTES) {
                $grown[$where] = intdiv($bytes - ($before[$where] ?? 0), 1024 * 1024);
            }
        }
        if ($grown !== []) {
            Log::warning('Worker disk changed during job', ['job' => $job, 'outcome' => $outcome, 'changed_mb' => $grown] + $this->megabytes($after));
        }
    }

    /** @return array<string, int> bytes used under each directory, and bytes free where temporary files go */
    public function measure(): array
    {
        $temp = $this->tempDirectory ?? sys_get_temp_dir();
        $free = @disk_free_space($temp);

        return [
            'temp' => $this->size($temp),
            'storage' => $this->size(storage_path()),
            'free' => $free === false ? 0 : (int) $free,
        ];
    }

    /**
     * @param  array<string, int>  $bytes
     * @return array<string, int>
     */
    private function megabytes(array $bytes): array
    {
        $megabytes = [];
        foreach ($bytes as $where => $value) {
            $megabytes[$where . '_mb'] = intdiv($value, 1024 * 1024);
        }

        return $megabytes;
    }

    private function size(string $directory): int
    {
        if (! is_dir($directory)) {
            return 0;
        }
        $bytes = 0;
        $entries = 0;
        try {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                // A folder another user owns is skipped, not the end of the count.
                \RecursiveIteratorIterator::CATCH_GET_CHILD,
            );
            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || ++$entries > self::MAX_ENTRIES) {
                    break;
                }
                if ($file->isFile() && ! $file->isLink()) {
                    $bytes += (int) @filesize($file->getPathname());
                }
            }
        } catch (\Throwable) {
            // A file that vanishes mid-walk, or one that can't be read, still leaves a usable figure.
        }

        return $bytes;
    }
}
