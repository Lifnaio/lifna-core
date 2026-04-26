<?php

namespace App\Console\Commands;

use App\Jobs\CollectUsageJob;
use App\Models\Site;
use Illuminate\Console\Command;

class CollectUsageCommand extends Command
{
    protected $signature = 'lifna:collect-usage';

    protected $description = 'Collect usage metrics for all active sites';

    public function handle(): int
    {
        $sites = Site::whereIn('status', ['active', 'billing_required'])->get();
        $count = 0;

        foreach ($sites as $site) {
            CollectUsageJob::dispatch($site)->onQueue('usage');
            $count++;
        }

        $this->info("Queued usage collection for {$count} site(s).");

        return self::SUCCESS;
    }
}
