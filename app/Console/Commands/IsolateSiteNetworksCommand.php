<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\RealSiteProvisioningService;
use Illuminate\Console\Command;

class IsolateSiteNetworksCommand extends Command
{
    protected $signature = 'lifna:isolate-site-networks {--site= : Limit to one site slug}';

    protected $description = 'Move each shared-host site onto its own Docker network, off lifna-net';

    public function handle(RealSiteProvisioningService $real): int
    {
        if (! config('lifna.docker.enabled')) {
            $this->info('Local Docker is off on this host; nothing to isolate.');

            return self::SUCCESS;
        }

        $sites = Site::whereHas('environments', fn ($query) => $query->whereNull('server_id'))
            ->when($this->option('site'), fn ($query, $slug) => $query->where('slug', $slug))
            ->orderBy('slug')
            ->get();

        $failed = 0;
        foreach ($sites as $site) {
            $result = $real->isolateSiteNetwork($site);
            if ($result['success']) {
                $this->line("{$site->slug}: " . str_replace("\n", "\n  ", trim($result['output'])));

                continue;
            }

            $failed++;
            $this->error("{$site->slug}: " . trim($result['output']));
        }

        $this->info("Checked {$sites->count()} site(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
