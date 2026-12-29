<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;

/**
 * Thin helper that opens an Action row, lets callers track progress, and closes it.
 * Used by deploy, sync, cache-clear, backup, etc. so the UI has a single timeline.
 */
class ActionRecorder
{
    public function start(string $type, ?Site $site, ?Environment $env, ?User $user, string $message = ''): Action
    {
        $action = Action::create([
            'site_id' => $site?->id ?? $env?->site_id,
            'environment_id' => $env?->id,
            'user_id' => $user?->id,
            'type' => $type,
            'status' => 'running',
            'progress' => 0,
            'message' => $message,
            'log' => '[' . now()->toTimeString() . '] ' . $message . "\n",
            'started_at' => now(),
        ]);

        $steps = match ($type) {
            'deploy' => [
                ['key' => 'backup', 'label' => 'Creating pre-deployment backup'],
                ['key' => 'prepare_release', 'label' => 'Preparing the release'],
                ['key' => 'build', 'label' => 'Running build commands'],
                ...$env?->hasCustomDeployCommands()
                    ? [['key' => 'deploy_commands', 'label' => 'Running deploy commands']]
                    : [
                        ['key' => 'updb', 'label' => 'Applying database updates'],
                        ['key' => 'cim', 'label' => 'Importing configuration'],
                        ['key' => 'cr', 'label' => 'Rebuilding Drupal caches'],
                    ],
                ['key' => 'health', 'label' => 'Running health checks'],
            ],
            // Adding an environment to a site that is already set up has none of the site's own steps.
            'provision' => $env instanceof Environment ? [
                ['key' => 'environment', 'label' => 'Creating the environment'],
            ] : [
                ['key' => 'allocate', 'label' => 'Allocating resources'],
                ['key' => 'runtime', 'label' => 'Preparing runtime and services'],
                ['key' => 'environment', 'label' => 'Creating the Drupal environment'],
                ['key' => 'deploy', 'label' => 'Deploying Drupal'],
                ['key' => 'health', 'label' => 'Performing health checks'],
            ],
            'sync' => [
                ['key' => 'prepare', 'label' => 'Preparing target environment'],
                ['key' => 'backup', 'label' => 'Backing up destination'],
                ['key' => 'code', 'label' => 'Synchronising code and dependencies'],
                ['key' => 'snapshot', 'label' => 'Preparing source snapshot'],
                ['key' => 'database', 'label' => 'Importing database'],
                ['key' => 'files', 'label' => 'Synchronising files'],
                ['key' => 'verify', 'label' => 'Clearing caches and verifying environment'],
            ],
            default => [],
        };
        if ($steps !== []) {
            $action->setSteps($steps);
        }

        return $action;
    }
}
