<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReleaseBuilder;
use Illuminate\Console\Command;

class ReapReleaseBuildsCommand extends Command
{
    protected $signature = 'lifna:reap-release-builds {--stale= : Minutes without a heartbeat before a build counts as abandoned}';

    protected $description = 'Fail abandoned release builds and remove leftover build containers, volumes and workspaces';

    public function handle(ReleaseBuilder $builder): int
    {
        $stale = $this->option('stale');
        $result = $builder->reapAbandoned(is_numeric($stale) ? (int) $stale : null);

        $this->info("Abandoned {$result['abandoned']} build(s); removed {$result['removed']} leftover workspace(s).");

        return self::SUCCESS;
    }
}
