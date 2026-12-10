<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReleaseRetentionService;
use Illuminate\Console\Command;

class PruneReleasesCommand extends Command
{
    protected $signature = 'lifna:prune-releases {--dry-run : Report what would expire without deleting}';

    protected $description = 'Expire release artifacts beyond the rollback policy, never touching live or in-flight releases';

    public function handle(ReleaseRetentionService $retention): int
    {
        $result = $retention->prune((bool) $this->option('dry-run'));

        $verb = $this->option('dry-run') ? 'Would expire' : 'Expired';
        $this->info("{$verb} {$result['expired']} release(s); {$result['failed']} failed.");

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
