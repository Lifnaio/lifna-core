<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\User;

class SiteBuildStepService
{
    public function __construct(private readonly ActionRecorder $recorder) {}

    /**
     * @param  array<string, string|null>  $scripts  Keyed by environment type.
     * @return bool Whether anything changed.
     */
    public function update(Site $site, ?User $user, array $scripts): bool
    {
        $next = [];
        $changes = [];
        foreach (Site::BUILD_STEP_TYPES as $type => $label) {
            $before = $site->buildStepsFor($type);
            $after = EnvironmentCommandService::normalise($scripts[$type] ?? $before, '') ?? '';
            if ($after !== '') {
                $next[$type] = $after;
            }
            if ($after !== $before) {
                $changes[$label] = [$before, $after];
            }
        }
        if ($changes === []) {
            return false;
        }

        $labels = implode(', ', array_keys($changes));
        $action = $this->recorder->start('commands_change', $site, null, $user, "Updated site-wide build steps for {$labels}");

        $site->update(['build_steps' => $next === [] ? null : $next]);

        foreach ($changes as $label => [$before, $after]) {
            $action->appendLog("{$label} build steps" . ($after === '' ? ' (cleared)' : '') . ":\n" . EnvironmentCommandService::diff($before, $after));
        }
        $action->update(['metadata' => array_merge($action->metadata ?? [], ['changed' => array_map(strtolower(...), array_keys($changes)), 'scope' => 'site'])]);
        $action->succeed("Updated site-wide build steps for {$labels}. They apply from the next deploy.");

        return true;
    }
}
