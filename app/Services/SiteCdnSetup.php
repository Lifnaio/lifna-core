<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\User;

/** Turns the CDN on for a site, or finishes a setup that stopped part-way. */
class SiteCdnSetup
{
    public function __construct(
        private readonly BunnyCdnService $bunny,
        private readonly ActionRecorder $recorder,
    ) {}

    public function run(Site $site, ?User $user): bool
    {
        $action = $this->recorder->start('cdn', $site, null, $user, "Turn on the CDN for {$site->name}");

        try {
            $site = $this->bunny->attachPullZone($site);
            $hostnames = $site->domains()->pluck('domain')->push($site->custom_domain)->filter()->unique();
            foreach ($hostnames as $hostname) {
                if (is_string($hostname)) {
                    $this->bunny->addCustomHostnameFor($site, $hostname);
                }
            }
            $site->update(['bunny_last_error' => null]);
            $action->succeed('The CDN is on.');

            return true;
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            $action->fail($e->getMessage());

            return false;
        }
    }
}
