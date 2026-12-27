<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UptimeMonitorService;
use Illuminate\Console\Command;

class CheckUptimeCommand extends Command
{
    protected $signature = 'lifna:check-uptime';

    protected $description = 'Check every live site and email owners when one goes down or comes back';

    public function handle(UptimeMonitorService $uptime): int
    {
        if (! $uptime->enabled()) {
            $this->info('Uptime checks are off (LIFNA_UPTIME_ENABLED=false).');

            return self::SUCCESS;
        }

        $sent = $uptime->checkAll();
        $this->info("Sent {$sent} uptime alert(s).");

        return self::SUCCESS;
    }
}
