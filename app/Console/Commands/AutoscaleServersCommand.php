<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Infrastructure\ServerResizeService;
use Illuminate\Console\Command;

class AutoscaleServersCommand extends Command
{
    protected $signature = 'lifna:autoscale-servers';

    protected $description = 'Resize opted-in servers one size up when a day of use shows they are short of room';

    public function handle(ServerResizeService $resizes): int
    {
        $started = $resizes->autoscale();
        $this->info($started === [] ? 'No server needs resizing.' : 'Resizing ' . implode(', ', $started) . '.');

        return self::SUCCESS;
    }
}
