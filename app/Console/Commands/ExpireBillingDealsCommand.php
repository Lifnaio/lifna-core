<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\BillingDealService;
use Illuminate\Console\Command;

class ExpireBillingDealsCommand extends Command
{
    protected $signature = 'lifna:expire-billing-deals';

    protected $description = 'End free plans and discounts whose end date has passed';

    public function handle(BillingDealService $deals): int
    {
        $ended = $deals->expireDue();
        $this->info("Ended {$ended} billing deal(s).");

        return self::SUCCESS;
    }
}
