<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class SecureRedisSidecarsCommand extends Command
{
    protected $signature = 'lifna:secure-redis {--site= : Limit to one site slug}';

    protected $description = 'Require a per-site password on every Redis sidecar and rewrite tenant settings to match';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $query = Site::where('redis_enabled', true);
        if ($slug = $this->option('site')) {
            $query->where('slug', $slug);
        }

        $sites = $query->get();
        if ($sites->isEmpty()) {
            $this->info('No Redis-enabled sites matched.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($sites as $site) {
            $this->line("Securing Redis for {$site->slug}...");
            $result = $provisioner->secureRedisSidecar($site);
            if ($result['success']) {
                $this->info('  ' . str_replace("\n", "\n  ", trim($result['output'])));

                continue;
            }

            $failed++;
            $this->error('  failed: ' . trim($result['output']));
        }

        $this->info("Checked {$sites->count()} site(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
