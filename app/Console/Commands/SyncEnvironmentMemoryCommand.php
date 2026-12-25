<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\EnvironmentMemoryService;
use Illuminate\Console\Command;

class SyncEnvironmentMemoryCommand extends Command
{
    protected $signature = 'lifna:sync-environment-memory';

    protected $description = 'Share each Pod\'s spare memory between its live sites after its size or its sites change';

    public function handle(EnvironmentMemoryService $memory): int
    {
        foreach (Server::query()->where('provider', '!=', 'local')->where('status', 'active')->whereNull('resizing_to')->get() as $server) {
            // One server's trouble must not leave the others with the wrong caps.
            rescue(fn () => $memory->sync($server));
        }

        return self::SUCCESS;
    }
}
