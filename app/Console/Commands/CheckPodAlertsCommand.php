<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PodAlertService;
use Illuminate\Console\Command;

class CheckPodAlertsCommand extends Command
{
    protected $signature = 'lifna:check-pod-alerts';

    protected $description = 'Email admins when a Pod goes offline or runs short of disk or memory, and when it recovers';

    public function handle(PodAlertService $alerts): int
    {
        $sent = $alerts->checkAll();
        $this->info("Sent {$sent} Pod alert(s).");

        return self::SUCCESS;
    }
}
