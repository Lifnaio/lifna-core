<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Log;

/** Deletes temporary files whose job was killed before it could, which would otherwise fill a worker's disk. */
class WorkerDiskCleaner
{
    // Longer than any job may run (30 minutes), so a file another worker is still using is never touched.
    private const int STALE_AFTER_SECONDS = 3600;

    private const int SWEEP_EVERY_SECONDS = 600;

    private int $lastSweep = 0;

    public function sweepIfDue(): void
    {
        if (now()->getTimestamp() - $this->lastSweep < self::SWEEP_EVERY_SECONDS) {
            return;
        }
        $this->lastSweep = now()->getTimestamp();
        // Tidying up must never stop a worker from taking jobs.
        rescue(fn (): int => $this->sweep());
    }

    public function sweep(): int
    {
        $exports = config()->string('lifna.exports_path') . '/*/export-*';
        $patterns = [
            sys_get_temp_dir() . '/lifna-offsite-*',
            sys_get_temp_dir() . '/lifna-restore-*',
            $exports . '.part',
        ];
        // With local Docker, finished exports live here until they expire.
        if (! LocalDocker::enabled()) {
            $patterns[] = $exports . '.encrypted';
        }

        $staleBefore = now()->getTimestamp() - self::STALE_AFTER_SECONDS;
        $files = 0;
        $bytes = 0;
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $path) {
                $modified = @filemtime($path);
                $size = (int) @filesize($path);
                if (is_file($path) && $modified !== false && $modified < $staleBefore && @unlink($path)) {
                    $files++;
                    $bytes += $size;
                }
            }
        }
        if ($files > 0) {
            Log::warning('Removed temporary files left behind by a killed job', ['files' => $files, 'bytes' => $bytes]);
        }

        return $files;
    }
}
