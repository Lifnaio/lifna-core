<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DataExportService;
use Illuminate\Console\Command;

class ExpireDataExportsCommand extends Command
{
    protected $signature = 'lifna:expire-exports';

    protected $description = 'Delete expired data export files and mark export requests expired';

    public function handle(DataExportService $exports): int
    {
        $count = $exports->expireOldExports();

        $this->info("Expired {$count} data export(s).");

        return self::SUCCESS;
    }
}
