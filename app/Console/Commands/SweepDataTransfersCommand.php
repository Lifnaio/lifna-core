<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\DataTransferService;
use Illuminate\Console\Command;

class SweepDataTransfersCommand extends Command
{
    protected $signature = 'lifna:sweep-data-transfers';

    protected $description = 'Recover interrupted DDEV transfers and delete expired copies';

    public function handle(DataTransferService $transfers): int
    {
        $this->info("Handled {$transfers->sweep()} data transfer(s).");

        return self::SUCCESS;
    }
}
