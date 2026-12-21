<?php

declare(strict_types=1);

namespace App\Services\PilotApi;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;

/**
 * Links that hand one problem over to Lifna Pilot. Pilot asks the person to
 * connect the site (read-only by default) before it reads anything.
 */
class PilotLinks
{
    public function enabled(): bool
    {
        return config()->string('lifna.pilot.url') !== '';
    }

    public function fixDeployment(Deployment $deployment): ?string
    {
        $env = $deployment->environment;
        if ($deployment->status !== 'failed' || ! $env instanceof Environment || ! $env->site instanceof Site) {
            return null;
        }

        return $this->link('fix_deploy', $env->site, ['environment' => $env->slug, 'deployment' => $deployment->id]);
    }

    public function analysePerformance(Environment $env, int $hours): ?string
    {
        return $env->site instanceof Site ? $this->link('analyse_performance', $env->site, ['environment' => $env->slug, 'hours' => $hours]) : null;
    }

    public function analyseLogs(Environment $env, string $log = 'drupal'): ?string
    {
        return $env->site instanceof Site ? $this->link('analyse_logs', $env->site, ['environment' => $env->slug, 'log' => $log]) : null;
    }

    /** @param  array<string, int|string>  $context */
    private function link(string $intent, Site $site, array $context): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        return config()->string('lifna.pilot.url') . '/integrations/lifna-core/start?' . http_build_query([
            'intent' => $intent,
            'core' => config()->string('app.url'),
            'site' => $site->slug,
        ] + $context);
    }
}
