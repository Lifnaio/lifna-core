<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UptimeMonitorService;
use Illuminate\Console\Command;
use Throwable;

class CheckUptimeCommand extends Command
{
    protected $signature = 'lifna:check-uptime';

    protected $description = 'Keep a Better Stack monitor for every live site and email owners when one goes down or recovers';

    public function handle(UptimeMonitorService $uptime): int
    {
        if (! $uptime->enabled()) {
            $this->info('Uptime monitoring is off: LIFNA_BETTERSTACK_TOKEN is not set.');

            return self::SUCCESS;
        }

        $synced = $uptime->sync();
        $this->line("Monitors: {$synced['created']} created, {$synced['updated']} repointed, {$synced['removed']} removed.");

        try {
            $sent = $uptime->refresh();
        } catch (Throwable $e) {
            $this->error('Could not read monitor states from Better Stack: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->info("Sent {$sent} uptime alert(s).");

        return self::SUCCESS;
    }
}
