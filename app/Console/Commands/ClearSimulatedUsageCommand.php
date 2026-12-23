<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\UsageRecord;
use App\Models\UsageSnapshot;
use Illuminate\Console\Command;

class ClearSimulatedUsageCommand extends Command
{
    protected $signature = 'lifna:clear-simulated-usage {--force : Delete the rows instead of only listing them}';

    protected $description = 'Remove the made-up usage figures stored while an install ran on the mock provisioning driver';

    public function handle(): int
    {
        $records = UsageRecord::all()->filter(fn (UsageRecord $row): bool => $this->isSimulated($row));
        $snapshots = UsageSnapshot::all()->filter(fn (UsageSnapshot $row): bool => $this->isSimulated($row));

        $rows = [];
        foreach (Site::withTrashed()->orderBy('name')->get() as $site) {
            $months = $records->where('site_id', $site->id)->count();
            $days = $snapshots->where('site_id', $site->id)->count();
            if ($months + $days > 0) {
                $rows[] = [$site->name, $months, $days];
            }
        }
        $this->table(['Site', 'Monthly totals', 'Daily figures'], $rows);

        if (! $this->option('force')) {
            $this->info("Found {$records->count()} made-up monthly total(s) and {$snapshots->count()} made-up daily figure(s). Nothing was deleted: run again with --force to delete them.");

            return self::SUCCESS;
        }

        UsageRecord::whereKey($records->modelKeys())->delete();
        UsageSnapshot::whereKey($snapshots->modelKeys())->delete();
        $this->info("Deleted {$records->count()} made-up monthly total(s) and {$snapshots->count()} made-up daily figure(s).");

        return self::SUCCESS;
    }

    // Made-up sizes are whole tenths of a megabyte. Measured ones are counted in bytes, so the database and
    // the files both landing exactly on a tenth is not something a real site does.
    private function isSimulated(UsageRecord|UsageSnapshot $row): bool
    {
        return $this->isWholeTenth((int) $row->db_size_bytes) && $this->isWholeTenth((int) $row->files_size_bytes);
    }

    private function isWholeTenth(int $bytes): bool
    {
        return $bytes > 0 && (int) (round($bytes / 1024 / 1024 * 10) / 10 * 1024 * 1024) === $bytes;
    }
}
