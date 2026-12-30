<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PreviewLifecycleService;
use Illuminate\Console\Command;

class StopExpiredPreviewsCommand extends Command
{
    protected $signature = 'lifna:stop-expired-previews';

    protected $description = "Stop branch previews that have run longer than their site's preview time limit";

    public function handle(PreviewLifecycleService $previews): int
    {
        $this->info('Stopped ' . $previews->stopExpired() . ' preview(s).');

        return self::SUCCESS;
    }
}
