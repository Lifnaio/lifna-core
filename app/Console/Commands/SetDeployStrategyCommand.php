<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Console\Command;

class SetDeployStrategyCommand extends Command
{
    protected $signature = 'lifna:deploy-strategy {site : Site slug} {environment : Environment slug} {strategy? : git or artifact; omit to show the current one}';

    protected $description = 'Show or change whether an environment deploys from Git or from signed releases';

    public function handle(): int
    {
        $site = Site::query()->where('slug', (string) $this->argument('site'))->first();
        $env = $site instanceof Site ? $site->environments()->where('slug', (string) $this->argument('environment'))->first() : null;
        if (! $site instanceof Site || ! $env instanceof Environment) {
            $this->error('No environment with that site and environment slug.');

            return self::FAILURE;
        }

        $label = "{$site->slug}/{$env->slug}";
        $strategy = $this->argument('strategy');
        if (! is_string($strategy)) {
            $this->info("{$label} deploys from " . ($env->deploy_strategy ?? 'git') . '.');

            return self::SUCCESS;
        }

        if (! in_array($strategy, ['git', 'artifact'], true)) {
            $this->error('The strategy must be git or artifact.');

            return self::FAILURE;
        }
        if ($strategy === 'artifact' && ! config()->boolean('lifna.releases.enabled')) {
            $this->error('Artifact deploys are off. Set LIFNA_ARTIFACT_DEPLOYS=true on a test installation first.');

            return self::FAILURE;
        }

        $env->update(['deploy_strategy' => $strategy]);
        $this->info("{$label} now deploys from {$strategy}. It takes effect on the next deploy.");

        return self::SUCCESS;
    }
}
