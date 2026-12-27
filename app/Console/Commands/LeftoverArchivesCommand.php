<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\LeftoverArchiveReport;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

class LeftoverArchivesCommand extends Command
{
    protected $signature = 'lifna:leftover-archives {--files : List every file instead of a total per site}';

    protected $description = 'List backups, exports, DDEV copies and releases in storage that nothing in Lifna points to any more. Deletes nothing';

    public function handle(LeftoverArchiveReport $report): int
    {
        $files = $report->files();
        if ($files === []) {
            $this->info('No leftover archives found.');

            return self::SUCCESS;
        }

        if ($this->option('files')) {
            $this->table(['Type', 'Disk', 'File', 'Size', 'Stored'], array_map(fn (array $file): array => [
                $file['type'], $file['disk'], $file['path'], $this->size([$file]), $this->day($file['modified']),
            ], $files));
        } else {
            $groups = [];
            foreach ($files as $file) {
                $groups[$file['type'] . '|' . $file['site']][] = $file;
            }
            $this->table(['Type', 'Site', 'Site still in Lifna', 'Files', 'Size', 'Oldest', 'Newest'], array_map(fn (array $group): array => [
                $group[0]['type'],
                $group[0]['site'],
                match ($group[0]['site_exists']) {
                    true => 'yes',
                    false => 'no',
                    null => 'unknown',
                },
                count($group),
                $this->size($group),
                $this->day(min(array_column($group, 'modified'))),
                $this->day(max(array_column($group, 'modified'))),
            ], array_values($groups)));
        }

        $this->line(count($files) . ' leftover file(s), ' . $this->size($files) . ' in total. Nothing was deleted.');
        $this->warn('If another Lifna installation uses the same bucket, its files are listed here too. Check before deleting any.');

        return self::SUCCESS;
    }

    /** @param  array<array{bytes: int}>  $files */
    private function size(array $files): string
    {
        return (string) Number::fileSize(array_sum(array_column($files, 'bytes')), maxPrecision: 1);
    }

    private function day(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp)->toDateString();
    }
}
