<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\EndOfLifeService;
use Illuminate\Console\Command;

class RefreshEndOfLifeDataCommand extends Command
{
    protected $signature = 'lifna:refresh-end-of-life';

    protected $description = 'Fetch PHP, Drupal, database and Node.js end-of-life dates from endoflife.date';

    public function handle(EndOfLifeService $endOfLife): int
    {
        $refreshed = $endOfLife->refresh();
        $this->info("Refreshed end-of-life dates for {$refreshed} product(s).");

        return self::SUCCESS;
    }
}
