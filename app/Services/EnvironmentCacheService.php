<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

class EnvironmentCacheService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly CdnPurgeService $cdnPurge,
        private readonly ActionRecorder $recorder,
    ) {}

    public function clear(Site $site, Environment $env, User $user, string $suffix = ''): Action
    {
        $action = $this->recorder->start('cache_clear', $site, $env, $user, "Clear Drupal cache on {$env->name}{$suffix}");

        $result = $this->provisioner->runDrushCommand($env, 'cache:rebuild');
        $action->update(['log' => ($action->log ?? '') . trim((string) $result['output']) . "\n"]);

        if ($result['success']) {
            $purge = $this->cdnPurge->purgeAfterProductionChange($env);
            if ($purge['attempted']) {
                $action->appendLog($purge['message']);
            }
            $action->succeed("Cache cleared for {$env->name}.");
        } else {
            $action->fail('drush cache:rebuild failed: ' . trim((string) $result['output']));
        }

        return $action->refresh();
    }
}
