<?php

namespace App\Console\Commands;

use App\Services\AgencyPayoutService;
use Illuminate\Console\Command;

class ProcessPayoutsCommand extends Command
{
    protected $signature = 'lifna:process-payouts {--period=}';

    protected $description = 'Calculate and record agency markup payouts for the period';

    public function handle(AgencyPayoutService $payoutService): int
    {
        $period = $this->option('period') ?? now()->subMonth()->format('Y-m');
        $this->info("Processing payouts for period: {$period}");

        $payoutService->calculateMonthlyPayouts($period);

        $this->info("Payouts calculated for {$period}.");

        return self::SUCCESS;
    }
}
